<?php

namespace App\Support\Ai;

use App\Enums\RequirementCategory;
use App\Enums\RequirementTopic;
use App\Models\Tender;
use App\Support\Requirements\FoundRequirement;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Claude reads one tender document (docs/ai-plan.md, jobs 1 and 2): the real
 * requirements the bidder must meet, how bids are scored, the submission rules,
 * and whether the document belongs to this tender at all.
 *
 * Every requirement keeps the tender's exact words. A quote that can't be found
 * in the document is kept but marked unsure, so a person looks closer.
 */
class TenderReader extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        You read UK public-sector tender documents for a company that is deciding whether to bid.
        Your reader is the bid team. They need to know what the company must have, do or prove to win
        or stay in the competition, and nothing else, because every item you return becomes a line they
        must check and evidence.

        Return as requirements only things the BIDDER must have, do, prove or provide:
        - Pass/fail criteria (mandatory): minimum turnover, insurance levels, certificates, years trading,
          references, DBS checks, policies they must hold, forms and declarations they must submit, legal
          exclusion grounds they must not fall under.
        - Scored questions or criteria the bidder must answer (scored), with their weight in % if stated.

        Do NOT return as requirements:
        - What the council, authority or buyer must do, or what the law requires of the buyer
          ("local authorities must...", "the Council will..."). That is background.
        - How bids are scored: the split between quality, price and social value, scoring scales, formulas
          and the example numbers in them, tie-break rules, moderation. Put the split in `scoring`.
        - Submission mechanics: portal, deadline, file types, page or word limits, fonts, file names,
          clarification process, late bids. Put these in `submission_rules`.
        - General procurement process, timetable, definitions, contract background, or the same
          requirement twice. Merge duplicates into one.

        For each requirement:
        - title: short and plain, at most 12 words, e.g. "Public liability insurance of at least £5m".
        - statement: one sentence saying what the bidder must do or prove.
        - quote: the tender's exact words, copied character for character from the text (one sentence or
          clause, at most about 60 words). Never paraphrase the quote.
        - page: the page number from the "=== Page N ===" marker the quote is under.
        - section: the clause or question number if there is one (e.g. "4.2", "Q3"), otherwise null.
        - check: when the requirement is a hard, measurable rule, fill it in; otherwise type "none".
          turnover_min needs amount (GBP) and years; insurance_min needs kind and amount (GBP);
          certification needs name (e.g. "ISO 9001", "Cyber Essentials Plus"); years_trading needs years;
          case_studies needs count. Give one requirement per insurance type.
        - confidence: 0 to 100, how sure you are this is a real requirement for the bidder and read correctly.
        - reason: one short sentence on why it is a requirement (or why you are unsure).

        Also say who the document is for (buyer, reference, title as the document states them) and whether
        it belongs to the tender described below. Different buyer, or a clearly different reference or
        service, means "no". If the document doesn't say, answer "unsure".

        If the document has no requirements for the bidder (for example a contract or a pricing sheet with
        nothing to prove), return an empty list. Do not invent anything that isn't in the text.
        TXT;

    public function fits(string $text): bool
    {
        return mb_strlen($text) <= (int) config('services.anthropic.max_chars');
    }

    /**
     * @throws RuntimeException when Claude can't read it; the caller falls back to the keyword rules.
     */
    public function read(Tender $tender, string $documentName, string $text): TenderReading
    {
        $pages = explode("\f", $text);
        $numbered = '';
        foreach ($pages as $i => $page) {
            $numbered .= '=== Page '.($i + 1)." ===\n".trim($page)."\n\n";
        }

        $about = implode("\n", array_filter([
            "Buyer: {$tender->buyer_name}",
            $tender->reference ? "Reference: {$tender->reference}" : null,
            "Title: {$tender->title}",
        ]));

        [$json, $in, $out] = $this->ask(
            self::SYSTEM,
            "The tender this document was uploaded to:\n{$about}\n\n"
                ."Document file name: {$documentName}\n\n<document>\n{$numbered}</document>",
            self::schema(),
        );

        return new TenderReading(
            requirements: $this->requirements($json['requirements'] ?? [], $pages),
            summary: [
                'model' => $this->model(),
                'read_at' => now()->toIso8601ZuluString(),
                'document' => $json['document'] ?? null,
                'scoring' => $json['scoring'] ?? [],
                'submission_rules' => $json['submission_rules'] ?? [],
                'tokens' => ['in' => $in, 'out' => $out],
                'cost_usd' => self::cost($in, $out),
            ],
        );
    }

    /**
     * @param  array<int, mixed>  $items
     * @param  list<string>  $pages
     * @return list<array{requirement: FoundRequirement, confidence: int, reason: string}>
     */
    private function requirements(array $items, array $pages): array
    {
        $normalPages = array_map(self::normalise(...), $pages);
        $out = [];

        foreach ($items as $item) {
            if (! is_array($item) || ! filled($item['title'] ?? null) || ! filled($item['quote'] ?? null)) {
                continue;
            }

            $quote = trim((string) $item['quote']);
            $page = (int) ($item['page'] ?? 1);
            $confidence = max(0, min(100, (int) ($item['confidence'] ?? 50)));
            $reason = trim((string) ($item['reason'] ?? ''));

            // The quote must really be in the document. Find its page; if it isn't there word for word, flag it.
            $found = self::locate(self::normalise($quote), $normalPages, $page);
            if ($found === null) {
                $confidence = min($confidence, 40);
                $reason = trim($reason.' The quoted words were not found exactly in the document; check them against the original.');
            } else {
                $page = $found;
            }

            $category = ($item['category'] ?? '') === 'scored' ? RequirementCategory::Scored : RequirementCategory::Mandatory;
            $weight = $category === RequirementCategory::Scored && is_int($item['weight'] ?? null) && $item['weight'] > 0 && $item['weight'] <= 100
                ? $item['weight'] : null;

            $out[] = [
                'requirement' => new FoundRequirement(
                    title: Str::limit(Str::ucfirst(trim((string) $item['title'])), 110, '…', preserveWords: true),
                    text: trim((string) ($item['statement'] ?? $item['title'])),
                    category: $category,
                    topic: RequirementTopic::tryFrom((string) ($item['topic'] ?? '')) ?? RequirementTopic::Technical,
                    page: $page,
                    section: filled($item['section'] ?? null) ? Str::limit((string) $item['section'], 30, '') : null,
                    quote: Str::limit($quote, 1000, '…'),
                    check: self::check($item['check'] ?? null),
                    // Two requirements can share one sentence (public and employer's liability).
                    key: 'ai#'.$quote.'#'.Str::lower((string) $item['title']),
                    weight: $weight,
                ),
                'confidence' => $confidence,
                'reason' => Str::limit($reason, 480, '…'),
            ];
        }

        return $out;
    }

    /**
     * The hard rule in the shape the eligibility checker already uses.
     *
     * @return array<string, mixed>|null
     */
    private static function check(mixed $c): ?array
    {
        if (! is_array($c)) {
            return null;
        }
        $amount = is_int($c['amount'] ?? null) && $c['amount'] > 0 ? $c['amount'] : null;
        $years = is_int($c['years'] ?? null) && $c['years'] > 0 ? $c['years'] : null;
        $count = is_int($c['count'] ?? null) && $c['count'] > 0 ? $c['count'] : null;

        return match ($c['type'] ?? 'none') {
            'turnover_min' => $amount ? ['type' => 'turnover_min', 'amount' => $amount, 'years' => $years ?? 1] : null,
            'insurance_min' => $amount && in_array($c['kind'] ?? null, ['public', 'employers', 'professional'], true)
                ? ['type' => 'insurance_min', 'kind' => $c['kind'], 'amount' => $amount] : null,
            'certification' => filled($c['name'] ?? null) ? ['type' => 'certification', 'name' => trim((string) $c['name'])] : null,
            'years_trading' => $years ? ['type' => 'years_trading', 'years' => $years] : null,
            'case_studies' => $count ? ['type' => 'vault_documents', 'category' => 'experience', 'count' => $count] : null,
            default => null,
        };
    }

    /** Lower case, letters and digits only, single spaces: PDF text differs in quotes, dashes and line breaks. */
    private static function normalise(string $s): string
    {
        $s = Str::lower(Str::ascii($s));

        return trim((string) preg_replace('/[^a-z0-9£]+/u', ' ', $s));
    }

    /**
     * @param  list<string>  $pages  normalised
     */
    private static function locate(string $quote, array $pages, int $page): ?int
    {
        if ($quote === '') {
            return null;
        }
        if (isset($pages[$page - 1]) && str_contains($pages[$page - 1], $quote)) {
            return $page;
        }
        foreach ($pages as $i => $text) {
            if (str_contains($text, $quote)) {
                return $i + 1;
            }
        }
        // A quote that runs over a page break.
        $all = implode(' ', $pages);

        return str_contains($all, $quote) ? max(1, $page) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function schema(): array
    {
        $str = ['type' => 'string'];
        $nullableStr = ['type' => ['string', 'null']];
        $nullableInt = ['type' => ['integer', 'null']];
        $object = fn (array $props) => [
            'type' => 'object',
            'properties' => $props,
            'required' => array_keys($props),
            'additionalProperties' => false,
        ];

        return $object([
            'document' => $object([
                'buyer' => $nullableStr,
                'reference' => $nullableStr,
                'title' => $nullableStr,
                'matches_tender' => ['type' => 'string', 'enum' => ['yes', 'no', 'unsure']],
                'mismatch_reason' => $nullableStr,
            ]),
            'requirements' => ['type' => 'array', 'items' => $object([
                'title' => $str,
                'statement' => $str,
                'quote' => $str,
                'page' => ['type' => 'integer'],
                'section' => $nullableStr,
                'category' => ['type' => 'string', 'enum' => ['mandatory', 'scored']],
                'topic' => ['type' => 'string', 'enum' => array_map(fn (RequirementTopic $t) => $t->value, RequirementTopic::cases())],
                'weight' => $nullableInt,
                'check' => $object([
                    'type' => ['type' => 'string', 'enum' => ['none', 'turnover_min', 'insurance_min', 'certification', 'years_trading', 'case_studies']],
                    'amount' => $nullableInt,
                    'years' => $nullableInt,
                    'kind' => ['anyOf' => [['type' => 'string', 'enum' => ['public', 'employers', 'professional']], ['type' => 'null']]],
                    'name' => $nullableStr,
                    'count' => $nullableInt,
                ]),
                'confidence' => ['type' => 'integer'],
                'reason' => $str,
            ])],
            'scoring' => ['type' => 'array', 'items' => $object([
                'criterion' => $str,
                'weight' => $nullableInt,
                'page' => ['type' => 'integer'],
            ])],
            'submission_rules' => ['type' => 'array', 'items' => $object([
                'rule' => $str,
                'page' => ['type' => 'integer'],
            ])],
        ]);
    }
}
