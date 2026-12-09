<?php

namespace App\Support\Ai;

use App\Models\CompanyProfile;
use App\Support\Tenders\TextExtractor;
use Carbon\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Claude reads one evidence vault document (docs/ai-plan.md, job 3): PDF, Word, a scan
 * or a phone photo. It decides what the document is, fills in its details from the
 * document itself, and says whose it is and anything odd about it.
 *
 * The answer is saved on the document, so it is read once. Its short summary of facts
 * is what the eligibility check reads later (job 4), not the whole file.
 */
class VaultReader extends ClaudeReader
{
    /** Claude takes PDFs up to 32 MB per request; base64 adds a third. */
    private const MAX_PDF_BYTES = 20 * 1024 * 1024;

    /** Claude's limit for one image. */
    private const MAX_IMAGE_BYTES = 5 * 1024 * 1024;

    /** Evidence slot ids, as in resources/js/data/evidence-slots.ts. */
    public const KINDS = ['incorp', 'accounts', 'el', 'pl', 'pi', 'cep', 'iso', 'case', 'cv', 'crp', 'sv', 'hs', 'other'];

    private const SYSTEM = <<<'TXT'
        You read documents a UK company keeps as evidence for public-sector tenders: certificates of
        incorporation, accounts, insurance certificates, ISO and Cyber Essentials certificates, case
        studies, CVs and policies. They may be PDFs, scans or phone photos.

        Read what the document itself says. Never guess: if a detail isn't in the document, use null.
        Dates are YYYY-MM-DD. Money is whole pounds (GBP), no symbols.

        kind, one of:
        incorp = certificate of incorporation (or change of name); accounts = annual accounts or financial
        statements; el = employer's liability insurance; pl = public (and products) liability insurance;
        pi = professional indemnity insurance; cep = Cyber Essentials or Cyber Essentials Plus;
        iso = an ISO certificate; case = case study or client reference; cv = CV; crp = carbon reduction
        plan; sv = social value policy or plan; hs = health and safety policy; other = anything else.
        One insurance certificate can cover several types: choose the main one and list the others in
        `details.insurance_types`.

        expires_at: only when the document states an expiry, end of cover or "valid until" date.
        A certificate of incorporation, accounts, a CV, a case study and most policies do not expire:
        use null for them, even if they show other dates.

        details: fill in what applies to this kind of document.
        - incorp: company name, company number, date of incorporation (issued_at).
        - accounts: year end, turnover, profit (loss as negative), accountant or auditor.
        - insurance: insurer (issuer), policy number (reference), each type with its cover, expiry.
        - certificates: standard (e.g. "ISO 9001:2015", "Cyber Essentials Plus"), certifying body (issuer),
          certificate number (reference), scope, expiry.
        - case study: client, what was delivered, when, contract value.
        - CV: person's name, role, qualifications.

        company_name and company_number: the company the document is about or issued to, as written.

        summary: 1 to 3 short sentences of the facts this document proves, for a bid team checking tender
        requirements later, e.g. "Employer's liability cover of £10,000,000 with Aviva, policy EL-123, valid
        until 31 March 2027, for Bluewave Networks Ltd." Facts only, no opinions.

        problems: anything a careful reviewer would flag: unreadable or cut-off parts, pages that seem
        missing, no signature where one is expected, dates that contradict each other, a draft or sample
        watermark, or a company name that differs from the company described below. Empty list if none.
        Do not report expiry or the company match as problems; those are checked separately.
        Report only what would matter to a buyer checking a bid. Don't report missing logos, letterheads,
        stamps or seals, or a signature image missing from a digital document that names who signed it;
        many genuine documents are issued digitally. Don't report that a summary leaves out detail the
        document doesn't need for what it is used for.

        readable: false only if you cannot read the document at all.
        confidence: 0 to 100, how sure you are of what the document is and of the details you read.
        TXT;

    public function __construct(private TextExtractor $extractor) {}

    /**
     * @return array<string, mixed> Claude's reading, plus model, cost and when it was read
     *
     * @throws RuntimeException when Claude can't read it; the caller falls back to the rules without AI.
     */
    public function read(string $localPath, string $extension, string $fileName, ?CompanyProfile $profile, ?string $claimedTitle = null): array
    {
        $about = $profile === null ? 'No company profile yet.' : implode("\n", array_filter([
            'Company: '.($profile->legal_name ?: '(not given)'),
            $profile->trading_name ? "Trading as: {$profile->trading_name}" : null,
            $profile->company_number ? "Company number: {$profile->company_number}" : null,
        ]));
        $intro = 'Today is '.now()->toDateString().".\nThe company that uploaded this document:\n{$about}\n\n"
            ."File name: {$fileName}\n"
            .($claimedTitle ? "The uploader says it is: {$claimedTitle}\n" : '');

        [$json, $in, $out] = $this->ask(self::SYSTEM, $this->content($localPath, $extension, $intro), self::schema(), 4000);

        return [
            ...$json,
            'model' => $this->model(),
            'read_at' => now()->toIso8601ZuluString(),
            'tokens' => ['in' => $in, 'out' => $out],
            'cost_usd' => self::cost($in, $out),
        ];
    }

    /**
     * What the upload form fills in, in the shape `DocumentReader::read()` returns (plus a few more).
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>
     */
    public static function forForm(array $r): array
    {
        $kind = in_array($r['kind'] ?? null, self::KINDS, true) && $r['kind'] !== 'other' ? $r['kind'] : null;
        $d = $r['details'] ?? [];
        $cover = in_array($kind, ['el', 'pl', 'pi'], true) ? self::coverFor($kind, $d) : null;

        return [
            'readable' => (bool) ($r['readable'] ?? false),
            'kind' => $kind,
            'issuer' => self::text($r['issuer'] ?? null),
            'reference' => self::text($r['reference'] ?? null),
            'issued_at' => self::date($r['issued_at'] ?? null),
            'expires_at' => self::date($r['expires_at'] ?? null),
            'fact' => $cover !== null ? 'Cover: £'.number_format($cover) : null,
            'summary' => self::text($r['summary'] ?? null),
            'confidence' => (int) ($r['confidence'] ?? 0),
            'ai' => true,
            // What it really is, "other" included, so the form can say "this isn't a certificate of incorporation".
            'read_as' => in_array($r['kind'] ?? null, self::KINDS, true) ? $r['kind'] : 'other',
            'company_name' => self::text($r['company_name'] ?? null),
        ];
    }

    /**
     * The cover of one insurance type, from `details.insurance_types`.
     *
     * @param  array<string, mixed>  $details
     */
    public static function coverFor(string $kind, array $details): ?int
    {
        foreach ($details['insurance_types'] ?? [] as $t) {
            if (($t['type'] ?? null) === $kind && is_int($t['cover'] ?? null) && $t['cover'] > 0) {
                return $t['cover'];
            }
        }

        return null;
    }

    /**
     * The user message: the document itself, then what we know.
     *
     * @return list<array<string, mixed>>
     */
    private function content(string $localPath, string $extension, string $intro): array
    {
        $size = (int) filesize($localPath);
        $ask = ['type' => 'text', 'text' => $intro.'Read the document above.'];

        if ($extension === 'pdf' && $size <= self::MAX_PDF_BYTES) {
            return [
                ['type' => 'document', 'source' => ['type' => 'base64', 'mediaType' => 'application/pdf', 'data' => base64_encode((string) file_get_contents($localPath))]],
                $ask,
            ];
        }

        if (in_array($extension, ['png', 'jpg', 'jpeg'], true)) {
            if ($size > self::MAX_IMAGE_BYTES) {
                throw new RuntimeException('The photo is larger than 5 MB.');
            }

            return [
                ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => $extension === 'png' ? 'image/png' : 'image/jpeg', 'data' => base64_encode((string) file_get_contents($localPath))]],
                $ask,
            ];
        }

        // Word documents, and PDFs too large to send whole: their text.
        $text = trim((string) $this->extractor->extract($localPath, $extension)->text);
        if (mb_strlen($text) < 20) {
            throw new RuntimeException('No text could be read from it.');
        }

        return [['type' => 'text', 'text' => "<document>\n".Str::limit($text, 200000, '…')."\n</document>\n\n".$intro.'Read the document above.']];
    }

    private static function text(mixed $s): ?string
    {
        return is_string($s) && trim($s) !== '' ? Str::limit(trim($s), 250, '…') : null;
    }

    public static function date(mixed $s): ?string
    {
        if (! is_string($s) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $s)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $str = ['type' => ['string', 'null']];
        $int = ['type' => ['integer', 'null']];

        return self::object([
            'readable' => ['type' => 'boolean'],
            'kind' => ['type' => 'string', 'enum' => self::KINDS],
            'company_name' => $str,
            'company_number' => $str,
            'issuer' => $str,
            'reference' => $str,
            'issued_at' => $str,
            'expires_at' => $str,
            'details' => self::object([
                'insurance_types' => ['type' => 'array', 'items' => self::object([
                    'type' => ['type' => 'string', 'enum' => ['el', 'pl', 'pi', 'other']],
                    'cover' => $int,
                ])],
                'standard' => $str,
                'scope' => $str,
                'year_end' => $str,
                'turnover' => $int,
                'profit' => $int,
                'accountant' => $str,
                'client' => $str,
                'contract_value' => $int,
                'person' => $str,
            ]),
            'summary' => ['type' => 'string'],
            'problems' => ['type' => 'array', 'items' => ['type' => 'string']],
            'confidence' => ['type' => 'integer'],
        ]);
    }
}
