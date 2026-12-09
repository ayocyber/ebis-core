<?php

namespace App\Support\Vault;

use App\Models\CompanyProfile;
use App\Models\VaultDocument;
use App\Support\Ai\VaultReader;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Turns Claude's reading of a vault document (job 3) into the vault's check notes:
 * is it the document it claims to be, is it this company's, is it in date, do the
 * details typed in match the document, and anything else odd.
 *
 * The comparisons are done here, in code, from what Claude read, so they are
 * the same every time.
 */
class AiCheck
{
    private const KIND_NAMES = [
        'incorp' => 'a certificate of incorporation', 'accounts' => 'a set of accounts',
        'el' => 'an employer’s liability certificate', 'pl' => 'a public liability certificate',
        'pi' => 'a professional indemnity certificate', 'cep' => 'a Cyber Essentials certificate',
        'iso' => 'an ISO certificate', 'case' => 'a case study', 'cv' => 'a CV',
        'crp' => 'a carbon reduction plan', 'sv' => 'a social value policy', 'hs' => 'a health and safety policy',
        'other' => 'another kind of document',
    ];

    /** Documents that don't expire, so an expiry date typed in for them is a mistake. */
    private const NO_EXPIRY = [
        'incorp' => 'a certificate of incorporation', 'accounts' => 'a set of accounts',
        'case' => 'a case study', 'cv' => 'a CV',
    ];

    /**
     * What a vault title says the document is: "Latest accounts" → accounts. Titles are short
     * and written by people, so this matches looser words than the document reader does.
     */
    public static function kindOfTitle(string $title): ?string
    {
        return match (true) {
            (bool) preg_match('/incorporat/i', $title) => 'incorp',
            (bool) preg_match('/employer/i', $title) => 'el',
            (bool) preg_match('/public (?:and products )?liability/i', $title) => 'pl',
            (bool) preg_match('/professional indemnity|\bPI\b/i', $title) => 'pi',
            (bool) preg_match('/cyber essentials/i', $title) => 'cep',
            (bool) preg_match('/\bISO\b/i', $title) => 'iso',
            (bool) preg_match('/\baccounts\b|financial statements?|annual report/i', $title) => 'accounts',
            (bool) preg_match('/case stud/i', $title) => 'case',
            (bool) preg_match('/\bCV\b|curriculum vitae/i', $title) => 'cv',
            (bool) preg_match('/carbon reduction/i', $title) => 'crp',
            (bool) preg_match('/social value/i', $title) => 'sv',
            (bool) preg_match('/health (?:and|&) safety/i', $title) => 'hs',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $r  VaultReader::read()
     */
    public static function result(array $r, VaultDocument $doc, ?CompanyProfile $profile, ?Carbon $today = null): CheckResult
    {
        if (! ($r['readable'] ?? false)) {
            return CheckResult::unreadable('ProcurPilot couldn’t read this document. Check it yourself, or upload a clearer copy.');
        }

        $today = ($today ?? now())->copy()->startOfDay();
        $notes = [];
        $kind = $r['kind'] ?? 'other';
        $details = is_array($r['details'] ?? null) ? $r['details'] : [];

        // 1. The right kind of document for its title.
        $expected = self::kindOfTitle($doc->title);
        $isType = $kind === $expected
            || (in_array($expected, ['el', 'pl', 'pi'], true) && VaultReader::coverFor($expected, $details) !== null);
        if ($expected !== null) {
            $notes[] = $isType
                ? ['level' => 'ok', 'text' => 'Looks like '.self::KIND_NAMES[$expected].'.']
                : ['level' => 'warn', 'wrong' => true, 'text' => 'This looks like '.(self::KIND_NAMES[$kind] ?? 'another document').', not '.self::KIND_NAMES[$expected].'. Is it the right file?'];
        }

        // 2. This company's document.
        if ($profile !== null) {
            self::company($r, $profile, $kind, $notes);
        }

        // 3. Dates.
        $read = VaultReader::date($r['expires_at'] ?? null);
        $entered = $doc->expires_at?->toDateString();
        $timeless = self::NO_EXPIRY[$expected ?? $kind] ?? null;
        if ($timeless !== null && $entered !== null && $read === null) {
            $notes[] = ['level' => 'warn', 'text' => ucfirst($timeless).' doesn’t expire, but an expiry date was entered. Remove it.'];
            $entered = null;
        } elseif ($read !== null && $entered !== null && $read !== $entered) {
            $notes[] = ['level' => 'warn', 'text' => 'The document says it expires on '.Carbon::parse($read)->format('j M Y').', but '.Carbon::parse($entered)->format('j M Y').' was entered. Check it.'];
        } elseif ($read !== null && $entered === null) {
            $notes[] = ['level' => 'warn', 'text' => 'The document expires on '.Carbon::parse($read)->format('j M Y').'. Add the expiry date so you are reminded to renew it.'];
        }
        $expiry = $entered ?? $read;
        if ($expiry !== null && Carbon::parse($expiry)->lt($today)) {
            $notes[] = ['level' => 'warn', 'text' => 'It expired on '.Carbon::parse($expiry)->format('j M Y').'. Upload the renewed one.'];
        } elseif ($expiry !== null) {
            $notes[] = ['level' => 'ok', 'text' => 'In date until '.Carbon::parse($expiry)->format('j M Y').'.'];
        }

        // Who issued it, if someone typed it in.
        $issuer = self::coreName($r['issuer'] ?? null);
        $typed = self::coreName($doc->issuer);
        if ($issuer !== null && $typed !== null && ! self::sameIssuer($issuer, $typed)) {
            $notes[] = ['level' => 'warn', 'text' => "The document was issued by {$r['issuer']}, but “{$doc->issuer}” was entered. Check it."];
        }

        // 4. Insurance cover against the company profile.
        if ($profile !== null && in_array($expected ?? $kind, ['el', 'pl', 'pi'], true)) {
            self::cover($expected ?? $kind, $details, $profile, $notes);
        }

        // 5. Anything else odd.
        foreach (array_slice($r['problems'] ?? [], 0, 5) as $p) {
            if (is_string($p) && trim($p) !== '') {
                $notes[] = ['level' => 'warn', 'text' => Str::limit(trim($p), 240, '…')];
            }
        }

        if ((int) ($r['confidence'] ?? 100) < 60) {
            $notes[] = ['level' => 'warn', 'text' => 'ProcurPilot wasn’t sure how it read this document ('.(int) $r['confidence'].'% sure). Check the details yourself.'];
        }

        return new CheckResult($notes);
    }

    /** The name read from a document is clearly another company's, not this one's. */
    public static function otherCompany(?string $name, ?CompanyProfile $profile): bool
    {
        $theirs = self::coreName($name);
        $ours = $profile === null ? [] : array_filter([self::coreName($profile->legal_name), self::coreName($profile->trading_name)]);

        return $theirs !== null && $ours !== []
            && ! collect($ours)->contains(fn (string $o) => str_contains($theirs, $o) || str_contains($o, $theirs));
    }

    /**
     * @param  array<string, mixed>  $r
     * @param  list<array{level: string, text: string}>  $notes
     */
    private static function company(array $r, CompanyProfile $profile, string $kind, array &$notes): void
    {
        $theirs = self::coreName($r['company_name'] ?? null);
        $ours = array_filter([self::coreName($profile->legal_name), self::coreName($profile->trading_name)]);
        if ($theirs !== null && $ours !== []) {
            $same = collect($ours)->contains(fn (string $n) => str_contains($theirs, $n) || str_contains($n, $theirs));
            $notes[] = $same
                ? ['level' => 'ok', 'text' => 'It is in your company’s name.']
                : ['level' => 'warn', 'wrong' => true, 'text' => "This document is for {$r['company_name']}, not {$profile->legal_name}. Is it another company’s document?"];
        } elseif ($theirs === null && in_array($kind, ['incorp', 'accounts', 'el', 'pl', 'pi', 'cep', 'iso'], true) && $ours !== []) {
            $notes[] = ['level' => 'warn', 'text' => 'No company name was found on it. Check it is yours.'];
        }

        $number = self::digits($r['company_number'] ?? null);
        $mine = self::digits($profile->company_number);
        if ($number !== null && $mine !== null) {
            $notes[] = $number === $mine
                ? ['level' => 'ok', 'text' => "Your company number ({$profile->company_number}) is on it."]
                : ['level' => 'warn', 'text' => "It shows company number {$r['company_number']}, but yours is {$profile->company_number}."];
        }
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  list<array{level: string, text: string}>  $notes
     */
    private static function cover(string $kind, array $details, CompanyProfile $profile, array &$notes): void
    {
        $pattern = ['el' => '/employer/i', 'pl' => '/public/i', 'pi' => '/professional|indemnity/i'][$kind];
        $row = collect($profile->insurance ?? [])->first(fn ($r) => preg_match($pattern, $r['label']));
        $read = VaultReader::coverFor($kind, $details);
        if ($row === null || $read === null) {
            return;
        }
        $profileCover = (int) $row['cover'];
        $notes[] = $read === $profileCover
            ? ['level' => 'ok', 'text' => 'The cover (£'.number_format($read).') matches your profile.']
            : ['level' => 'warn', 'text' => 'The document shows cover of £'.number_format($read).', but your profile says £'.number_format($profileCover).'. Check which is right.'];
    }

    /** "Bluewave Networks Ltd." → "bluewave networks" */
    private static function coreName(mixed $name): ?string
    {
        if (! is_string($name) || trim($name) === '') {
            return null;
        }
        $plain = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($name)))));
        $core = trim((string) preg_replace('/\b(ltd|limited|plc|llp|lp|inc|uk|the)\b/', '', $plain));
        $core = trim((string) preg_replace('/\s+/', ' ', $core));

        return mb_strlen($core) >= 3 ? $core : null;
    }

    /**
     * The same organisation, written differently: "Hartley & Co. (ICAEW)" and "Hartley & Co., Chartered
     * Accountants", or "Companies House" and "Registrar of Companies for England and Wales".
     */
    private static function sameIssuer(string $a, string $b): bool
    {
        $alias = fn (string $n) => preg_match('/\b(companies house|registrar of companies)\b/', $n) ? 'companies house' : $n;
        [$a, $b] = [$alias($a), $alias($b)];
        if (str_contains($a, $b) || str_contains($b, $a)) {
            return true;
        }
        $words = fn (string $n) => array_values(array_diff(explode(' ', $n),
            ['co', 'company', 'and', 'of', 'for', 'group', 'insurance', 'assurance', 'chartered', 'accountants', 'statutory', 'auditor', 'auditors', 'icaew', 'acca', 'bank']));
        [$wa, $wb] = [$words($a), $words($b)];

        // The distinctive name comes first: "hartley", "hiscox", "bsi", "barclays".
        return $wa !== [] && $wb !== [] && $wa[0] === $wb[0];
    }

    /** "SC 012345" → "12345"; company numbers can carry letters and leading zeros. */
    private static function digits(mixed $n): ?string
    {
        if (! is_string($n) || trim($n) === '') {
            return null;
        }
        $s = ltrim(strtoupper((string) preg_replace('/\s+/', '', $n)), '0');

        return $s !== '' ? $s : null;
    }
}
