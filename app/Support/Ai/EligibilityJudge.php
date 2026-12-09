<?php

namespace App\Support\Ai;

use App\Enums\AssessmentStatus as S;
use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\VaultDocument;
use App\Support\Eligibility\Outcome;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Claude judges the requirements no rule can check (docs/ai-plan.md, job 4): "describe
 * your safeguarding approach", "experience of similar services". It reads the company
 * profile and the saved summary of each vault document (not the whole files), and for
 * each requirement says Met / Partially met / Not met, why, and which document proves it.
 *
 * A person still agrees or changes every answer. "Met" always needs a proof document
 * from the vault; a promise the company has to make ("we will pay the Real Living Wage")
 * is left for the company to commit to.
 */
class EligibilityJudge extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        You help a UK company decide whether it qualifies for a public-sector tender. For each requirement
        below, judge whether the company meets it, using ONLY the company profile and the evidence vault
        listed. You never see documents that aren't listed, so if nothing listed proves a requirement, the
        answer is not_met (or unknown if the requirement is unclear). Never assume the company has something
        because it would be usual for a company like it.

        status:
        - met: a listed document clearly proves it. Give that document's id as proof_document_id and the fact
          from its summary that proves it as proof.
        - partially_met: some evidence, but not all of what is asked (e.g. one case study where two are asked,
          a similar but not the same service, a policy that doesn't cover everything asked).
        - not_met: nothing listed proves it.
        - unknown: the requirement is too unclear to judge, or it is a promise or declaration the company makes
          when it bids rather than something it proves (e.g. "confirm you will pay the Real Living Wage",
          "declare any conflicts of interest", "sign the form"). For those set commitment to true.

        reason: one or two plain sentences a bid manager can check, naming the document and the fact.
        fix: when not met or partially met, the one most useful thing to do, e.g. "Upload a case study of a
        SEND information service delivered for a council." Null when met.
        confidence: 0 to 100, how sure you are of the status.
        Judge every requirement listed, once, using its id.
        TXT;

    /**
     * @param  Collection<int, Requirement>  $requirements  the ones no rule can check
     * @param  Collection<int, VaultDocument>  $vault  current documents
     * @return array{outcomes: array<string, Outcome>, confidence: array<string, int>, cost_usd: float}
     */
    public function judge(Tender $tender, Collection $requirements, ?CompanyProfile $profile, Collection $vault): array
    {
        $docs = $vault->values();
        $evidence = $docs->map(fn (VaultDocument $d) => self::describe($d))->implode("\n");
        $list = $requirements->map(fn (Requirement $r) => implode("\n", [
            "<requirement id=\"{$r->id}\">",
            "{$r->code} · {$r->title} ({$r->category->value})",
            $r->quote ? "Tender's words: {$r->quote}" : "What is asked: {$r->text}",
            '</requirement>',
        ]))->implode("\n");

        $content = "Tender: {$tender->title}, for {$tender->buyer_name}. Deadline: {$tender->deadline->toDateString()}. Today: ".now()->toDateString().".\n\n"
            ."<company_profile>\n".self::profile($profile)."\n</company_profile>\n\n"
            ."<evidence_vault>\n".($evidence !== '' ? $evidence : '(empty: nothing has been uploaded)')."\n</evidence_vault>\n\n"
            ."<requirements>\n{$list}\n</requirements>";

        [$json, $in, $out] = $this->ask(self::SYSTEM, $content, self::schema(), 16000);

        $byId = $docs->keyBy('id');
        $outcomes = [];
        $confidence = [];
        foreach ($json['judgements'] ?? [] as $j) {
            $req = $requirements->firstWhere('id', $j['requirement_id'] ?? null);
            if (! $req instanceof Requirement || isset($outcomes[$req->id])) {
                continue;
            }
            $outcomes[$req->id] = $this->outcome($j, $byId->get($j['proof_document_id'] ?? ''), $tender->deadline);
            $confidence[$req->id] = max(0, min(100, (int) ($j['confidence'] ?? 50)));
        }

        return ['outcomes' => $outcomes, 'confidence' => $confidence, 'cost_usd' => self::cost($in, $out)];
    }

    /**
     * @param  array<string, mixed>  $j
     */
    private function outcome(array $j, ?VaultDocument $proof, Carbon $deadline): Outcome
    {
        $status = S::tryFrom((string) ($j['status'] ?? '')) ?? S::Unknown;
        $reason = Str::limit(trim((string) ($j['reason'] ?? '')), 600, '…');
        $fix = filled($j['fix'] ?? null) ? Str::limit(trim((string) $j['fix']), 300, '…') : null;
        $proofText = filled($j['proof'] ?? null) ? Str::limit(trim((string) $j['proof']), 300, '…') : null;

        if ($j['commitment'] ?? false) {
            return new Outcome(S::Unknown, 'A promise for you to make', $reason ?: 'This is something you confirm when you bid, not something you prove.',
                method: 'ai', fix: ['remedy' => $fix ?? 'Confirm the company commits to this, then set it to Met.', 'days' => 1]);
        }

        // Met needs proof a person can open. Without a real vault document, it isn't Met.
        if (in_array($status, [S::Met, S::PartiallyMet], true) && $proof === null) {
            return new Outcome(S::Unknown, 'ProcurPilot found no document to prove it', trim($reason.' No document in your vault was given as proof, so check it yourself.'),
                method: 'ai', fix: ['remedy' => $fix ?? 'Upload the document that proves this, or set the status yourself.', 'days' => 3]);
        }

        $facts = $proof === null ? [] : [array_filter([
            'id' => "doc-{$proof->id}",
            'label' => $proof->title,
            'value' => $proofText ?? ($proof->reference ?? $proof->title),
            'source' => $proof->category->factSource()->value,
            'documentName' => $proof->file_name,
            'verifiedAt' => $proof->created_at->toDateString(),
            'expiresAt' => $proof->expires_at?->toDateString(),
        ], fn ($v) => $v !== null)];

        $summary = match ($status) {
            S::Met => 'Proved by “'.$proof->title.'”',
            S::PartiallyMet => 'Partly proved by “'.$proof->title.'”',
            S::NotMet => 'Nothing in your vault proves it',
            S::Unknown => 'ProcurPilot couldn’t decide',
        };
        $evidence = $proof !== null ? ['scope' => 'company', 'title' => $proof->title, 'category' => $proof->category->value] : null;
        $outcome = new Outcome($status, $summary, $reason, method: 'ai', facts: $facts,
            fix: $status === S::Met ? null : array_filter(['remedy' => $fix ?? 'Add evidence that proves this to your vault.', 'days' => 5, 'evidence' => $evidence]));

        // Proof that expires before the deadline doesn't count in full (EVD-02).
        if ($status === S::Met && $proof->expires_at !== null && $proof->expires_at->lt($deadline->copy()->startOfDay())) {
            return new Outcome(S::PartiallyMet, "“{$proof->title}” expires before the deadline",
                $reason.' It expires on '.$proof->expires_at->format('j M Y').', before the deadline of '.$deadline->format('j M Y').'.',
                method: 'ai', facts: $facts,
                stale: ['factLabel' => $proof->title, 'expiresAt' => $proof->expires_at->toDateString()],
                fix: ['remedy' => "Renew “{$proof->title}” and upload the new version before the deadline.", 'days' => 10]);
        }

        return $outcome;
    }

    /** One vault document as the judge sees it: what it is and the facts it proves. */
    public static function describe(VaultDocument $d): string
    {
        $summary = $d->ai_reading['summary'] ?? null;
        $warnings = collect($d->check_notes ?? [])->where('level', 'warn')->pluck('text')->take(3)->implode(' ');

        return implode(' | ', array_filter([
            "[{$d->id}] {$d->title} ({$d->category->value})",
            $d->expires_at ? 'expires '.$d->expires_at->toDateString() : null,
            $summary ? 'Facts: '.$summary : ($d->summary ? 'Description: '.$d->summary : 'No summary: only the title is known.'),
            $warnings !== '' ? 'Check warnings: '.$warnings : null,
        ]));
    }

    public static function profile(?CompanyProfile $p): string
    {
        if ($p === null) {
            return '(no company profile yet)';
        }

        return implode("\n", array_filter([
            "Name: {$p->legal_name}".($p->trading_name ? " (trading as {$p->trading_name})" : ''),
            $p->company_number ? "Company number: {$p->company_number}" : null,
            $p->incorporated_at ? 'Incorporated: '.$p->incorporated_at->toDateString() : null,
            $p->sector ? "Sector: {$p->sector}" : null,
            $p->employees ? "Employees: {$p->employees}" : null,
            $p->turnover ? 'Turnover: '.collect($p->turnover)->map(fn ($t) => "{$t['year']}: £".number_format((int) $t['amount']))->implode(', ') : null,
            $p->insurance ? 'Insurance: '.collect($p->insurance)->map(fn ($i) => "{$i['label']} £".number_format((int) $i['cover']))->implode(', ') : null,
            $p->social_value ? 'Social value: '.implode('; ', $p->social_value) : null,
            $p->about ? 'About: '.Str::limit($p->about, 1500) : null,
        ]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $str = ['type' => ['string', 'null']];

        return self::object([
            'judgements' => ['type' => 'array', 'items' => self::object([
                'requirement_id' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['met', 'partially_met', 'not_met', 'unknown']],
                'commitment' => ['type' => 'boolean'],
                'proof_document_id' => $str,
                'proof' => $str,
                'reason' => ['type' => 'string'],
                'fix' => $str,
                'confidence' => ['type' => 'integer'],
            ])],
        ]);
    }
}
