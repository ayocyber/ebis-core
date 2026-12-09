<?php

namespace App\Support\Ai;

use App\Models\Assessment;
use App\Models\BidSection;
use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Models\VaultDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Job 6 (docs/ai-plan.md): "Draft with AI" writes a first draft of one bid section from the
 * requirements it answers, how bids are scored, and the company's own evidence.
 *
 * Rules: never invent (only claim what the evidence shows), cite the evidence for each claim as
 * [document title], flag what's missing, keep within the word limit, and remind the person to
 * declare AI use where the tender asks. People edit it; a person signs the bid off.
 */
class BidDrafter extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        You write the first draft of one section of a UK public-sector tender response, for a bid manager to
        edit. You are given the requirements this section answers (with the buyer's own words), how bids are
        scored, the company profile and the documents in the company's evidence vault.

        Rules:
        - NEVER INVENT. Claim only what the profile or a vault document shows: no made-up clients, numbers,
          names, accreditations, dates or results. False claims can get the company excluded. Where the
          evidence doesn't show something the buyer asks for, write a short placeholder in square brackets
          beginning "TO ADD:", e.g. [TO ADD: how you import pharmacy results], and list it in "missing".
        - Cite the evidence for every factual claim straight after it, using the document's exact title in
          square brackets, e.g. "… across 40 practices [Case study — Kent GP Federation]". For a fact from
          the company profile, cite [Company profile]. Use only titles from the vault list.
        - Promises the company makes when bidding (e.g. "we will pay the Real Living Wage") may be written as
          commitments, but list each in "commitments" so a person confirms the company will keep it.
        - Answer every point the buyer asks, in the order they will mark it, with headings only when the
          section is long. Plain, confident British English. No filler, no marketing superlatives.
        - Stay within the word limit when one is given (aim for 90–100% of it). Citations and placeholders
          count as words.
        - If the section already has text, keep the person's points and wording where you can and build the
          full answer around them.
        - The bid team may add notes (<team_notes>): ideas, facts about the company, or how they want it
          written. Follow them. A fact from the notes may be used and is cited [Team notes]. Notes don't
          override the buyer's rules or the word limit, and never invent beyond them.

        Return the draft, the vault document ids you cited, what's missing (each one sentence the bid manager
        can act on, e.g. "No evidence for importing pharmacy results. Add a case study, or this answer will
        score low."), and the commitments.
        TXT;

    /**
     * @param  Collection<int, Requirement>  $requirements  what this section answers
     * @param  Collection<string, Assessment>  $assessments  latest eligibility results, keyed by requirement id
     * @param  Collection<int, VaultDocument>  $vault
     * @return array{body: string, cited: list<string>, missing: list<string>, commitments: list<string>, unknownCitations: list<string>, words: int, overLimit: bool, declareAi: string|null, cost_usd: float}
     */
    public function draft(Tender $tender, BidSection $section, Collection $requirements, Collection $assessments, ?CompanyProfile $profile, Collection $vault, ?string $notes = null): array
    {
        $content = implode("\n", array_filter([
            "<tender>{$tender->title} · buyer: {$tender->buyer_name}".($tender->reference ? " · reference {$tender->reference}" : '').'</tender>',
            self::lotsLine($tender),
            "<section title=\"{$section->title}\"".($section->word_limit ? " word_limit=\"{$section->word_limit}\"" : '').'>',
            trim((string) $section->body) !== '' ? "Existing text:\n".trim((string) $section->body) : 'No text yet.',
            '</section>',
            '<requirements>',
            $requirements->isEmpty() ? '(none mapped: write from the section title)' : null,
            ...$requirements->map(fn (Requirement $r) => self::requirement($r, $assessments->get($r->id)))->all(),
            '</requirements>',
            '<how_bids_are_scored>',
            self::scoring($tender) ?: '(not known)',
            '</how_bids_are_scored>',
            '<company_profile>',
            EligibilityJudge::profile($profile),
            '</company_profile>',
            '<vault>',
            $vault->isEmpty() ? '(empty)' : $vault->map(fn (VaultDocument $d) => EligibilityJudge::describe($d))->implode("\n"),
            '</vault>',
            $notes !== null && trim($notes) !== '' ? "<team_notes>\n".trim($notes)."\n</team_notes>" : null,
        ], fn ($l) => $l !== null));

        $limit = $section->word_limit;
        [$json, $in, $out] = $this->ask(self::SYSTEM, $content, self::object([
            'body' => ['type' => 'string'],
            'cited_document_ids' => ['type' => 'array', 'items' => ['type' => 'string']],
            'missing' => ['type' => 'array', 'items' => ['type' => 'string']],
            'commitments' => ['type' => 'array', 'items' => ['type' => 'string']],
        ]), $limit ? min(32000, 6000 + $limit * 4) : 16000);

        $body = trim((string) ($json['body'] ?? ''));
        $titles = $vault->pluck('title')->map(fn ($t) => mb_strtolower(trim((string) $t)))->push('company profile')->push('team notes')->all();
        // A citation must name a real vault document; anything else is reported, never trusted.
        preg_match_all('/\[([^\]]+)\]/u', $body, $m);
        $unknown = collect($m[1])->map(fn ($c) => trim($c))
            ->reject(fn ($c) => Str::startsWith(mb_strtoupper($c), 'TO ADD') || in_array(mb_strtolower($c), $titles, true))
            ->unique()->values()->all();
        $words = $body === '' ? 0 : count(preg_split('/\s+/u', $body) ?: []);

        return [
            'body' => $body,
            'cited' => array_values(array_intersect(array_map('strval', $json['cited_document_ids'] ?? []), $vault->pluck('id')->all())),
            'missing' => self::lines($json['missing'] ?? []),
            'commitments' => self::lines($json['commitments'] ?? []),
            'unknownCitations' => $unknown,
            'words' => $words,
            'overLimit' => $limit !== null && $words > $limit,
            'declareAi' => self::declareAiRule($tender),
            'cost_usd' => self::cost($in, $out),
        ];
    }

    /**
     * Where the tender asks bidders to declare their use of AI, the words that say so.
     * Checked without AI, from the requirements and the submission rules Claude read.
     */
    public static function declareAiRule(Tender $tender): ?string
    {
        $pattern = '/\b(artificial intelligence|generative ai|\bai\b|chatgpt|large language model)/i';
        $declare = '/\b(declare|disclos|state|confirm|inform|notify|use of)\w*/i';

        // Suggestions count too: the rule is in the tender's own words, whether or not anyone confirmed it yet.
        $texts = Requirement::where('tender_id', $tender->id)->get(['title', 'text', 'quote'])
            ->flatMap(fn (Requirement $r) => [$r->quote, $r->text, $r->title]);
        $rules = collect(self::readings($tender, 'submission_rules'))->pluck('rule');

        foreach ($texts->merge($rules)->filter() as $text) {
            if (preg_match($pattern, (string) $text) && preg_match($declare, (string) $text)) {
                return Str::limit(trim((string) $text), 300, '…');
            }
        }

        return null;
    }

    private static function requirement(Requirement $r, ?Assessment $a): string
    {
        return implode("\n", array_filter([
            "- {$r->code} · {$r->title} ({$r->category->value}".($r->weight ? ", worth {$r->weight}%" : '').')',
            $r->quote ? "  Buyer's words: {$r->quote}" : "  Asked: {$r->text}",
            $a !== null ? "  Eligibility check: {$a->status->label()}: {$a->summary}" : null,
        ]));
    }

    private static function scoring(Tender $tender): string
    {
        return collect(self::readings($tender, 'scoring'))
            ->map(fn ($s) => '- '.($s['criterion'] ?? '').(isset($s['weight']) ? " ({$s['weight']}%)" : ''))
            ->unique()->take(30)->implode("\n");
    }

    /**
     * One list from what Claude read in each tender document, e.g. its scoring or submission rules.
     *
     * @return list<array<string, mixed>>
     */
    private static function readings(Tender $tender, string $key): array
    {
        $out = [];
        foreach (TenderDocument::where('tender_id', $tender->id)->withoutText()->get() as $d) {
            $list = $d->ai_reading[$key] ?? [];
            foreach (is_array($list) ? $list : [] as $item) {
                if (is_array($item)) {
                    $out[] = $item;
                }
            }
        }

        return $out;
    }

    /**
     * @param  mixed  $list
     * @return list<string>
     */
    private static function lines($list): array
    {
        return collect(is_array($list) ? $list : [])->map(fn ($l) => Str::limit(trim((string) $l), 300, '…'))
            ->filter()->take(15)->values()->all();
    }

    /** The lots the company chose with "Help me choose", so the draft names them. */
    private static function lotsLine(Tender $tender): ?string
    {
        $t = $tender->ai_triage;
        $chosen = $t['chosen'] ?? null;
        if (! is_array($chosen) || $chosen === []) {
            return null;
        }
        $names = collect($t['lots'] ?? [])->keyBy('key');

        return '<bidding_for>'.collect($chosen)->map(fn ($k) => 'Lot '.$k.(($n = $names[$k]['name'] ?? '') !== '' ? " ({$n})" : ''))->implode(', ').'</bidding_for>';
    }
}
