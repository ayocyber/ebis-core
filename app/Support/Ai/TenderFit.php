<?php

namespace App\Support\Ai;

use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\VaultDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Is this tender for us?": Claude compares what the tender is for, and what it asks of
 * bidders, with the company's profile and evidence, and gives a plain verdict. Shown on the
 * tender page so a poor fit is clear before any bid work starts. Guidance, not a decision.
 */
class TenderFit extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        You advise a UK company whether a public-sector tender is worth its time. You are given the tender
        (title, buyer, description, lots, and any requirements found so far) and the company's profile and
        evidence vault.

        Decide the fit:
        - good: the work is what this company does, and nothing found so far rules it out.
        - possible: related to what it does, or one lot fits, but there are real gaps (a registration,
          accreditation, kind of experience) it would need to close or partner for.
        - poor: the work is a different trade or profession (e.g. therapy, legal, construction for an IT
          firm), or it needs a licence/registration the company plainly doesn't have and can't get in time.

        reason: two or three plain sentences a business owner understands, naming the company's line of
        work and what the tender needs. Judge from the profile and evidence only; never assume experience
        that isn't there. If the profile and vault are nearly empty, say the verdict is based on little
        information. lots: for a tender with lots, the keys of lots that fit (empty if none). gaps: up to
        five short items the company would need (e.g. "HCPC-registered therapists"), empty for a good fit.
        TXT;

    /**
     * @param  Collection<int, Requirement>  $requirements
     * @param  Collection<int, VaultDocument>  $vault
     * @return array{verdict: 'good'|'possible'|'poor', reason: string, lots: list<string>, gaps: list<string>, cost_usd: float, at: string}
     */
    public function judge(Tender $tender, Collection $requirements, ?CompanyProfile $profile, Collection $vault): array
    {
        $lots = collect($tender->ai_triage['lots'] ?? [])->map(fn ($l) => "Lot {$l['key']}: {$l['name']}")->implode("\n");

        $content = implode("\n", array_filter([
            "<tender>\n{$tender->title}\nBuyer: {$tender->buyer_name}".($tender->sector ? "\nSector: {$tender->sector}" : ''),
            Str::limit((string) $tender->summary, 4000),
            '</tender>',
            $lots !== '' ? "<lots>\n{$lots}\n</lots>" : null,
            $requirements->isEmpty() ? null : "<requirements_found>\n".$requirements->take(60)->map(fn (Requirement $r) => "- {$r->title}")->implode("\n")."\n</requirements_found>",
            '<company_profile>', EligibilityJudge::profile($profile), '</company_profile>',
            '<vault>', $vault->isEmpty() ? '(empty)' : $vault->map(fn (VaultDocument $d) => EligibilityJudge::describe($d))->implode("\n"), '</vault>',
        ], fn ($l) => $l !== null));

        [$json, $in, $out] = $this->ask(self::SYSTEM, $content, self::object([
            'verdict' => ['type' => 'string', 'enum' => ['good', 'possible', 'poor']],
            'reason' => ['type' => 'string'],
            'lots' => ['type' => 'array', 'items' => ['type' => 'string']],
            'gaps' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]), 4000, 'low');

        $verdict = in_array($json['verdict'] ?? null, ['good', 'possible', 'poor'], true) ? $json['verdict'] : 'possible';

        return [
            'verdict' => $verdict,
            'reason' => Str::limit(trim((string) ($json['reason'] ?? '')), 600, '…'),
            'lots' => array_values(array_map('strval', array_slice((array) ($json['lots'] ?? []), 0, 20))),
            'gaps' => $verdict === 'good' ? [] : array_values(array_map(fn ($g) => Str::limit(trim((string) $g), 120, '…'), array_slice((array) ($json['gaps'] ?? []), 0, 5))),
            'cost_usd' => self::cost($in, $out),
            'at' => now()->toIso8601ZuluString(),
        ];
    }
}
