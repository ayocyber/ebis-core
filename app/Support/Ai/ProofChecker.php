<?php

namespace App\Support\Ai;

use App\Models\Requirement;
use App\Models\VaultDocument;
use Illuminate\Support\Str;

/**
 * Job 5 (docs/ai-plan.md): when a person marks a requirement Met and picks a vault
 * document as proof, Claude checks the document actually supports it, e.g. "You chose
 * 'Health and safety policy' as proof for ISO 9001. That document isn't an ISO certificate."
 *
 * It never blocks the person's decision: the finding is shown next to it.
 */
class ProofChecker extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        A bid manager has marked a tender requirement as met and chosen a document from the company's
        evidence vault as the proof. Say whether that document, as described, actually proves the
        requirement.

        supports:
        - yes: the document clearly proves what is asked.
        - partly: it is relevant but doesn't prove all of it (e.g. a different standard, an older year, one
          case study where two are asked, a policy that doesn't cover the point).
        - no: it is a different kind of document or doesn't address the requirement.
        - unclear: the description doesn't say enough to tell.

        reason: one plain sentence the bid manager can act on, naming the document, e.g. "You chose 'Health
        and safety policy' as proof for ISO 9001. That document isn't an ISO certificate."
        confidence: 0 to 100.
        TXT;

    /**
     * @return array{supports: string, reason: string, confidence: int, cost_usd: float}
     */
    public function check(Requirement $req, VaultDocument $doc, string $why): array
    {
        $reading = $doc->ai_reading ?? [];
        $notes = collect($doc->check_notes ?? [])->where('level', 'warn')->pluck('text')->take(3)->implode(' ');

        $content = implode("\n", array_filter([
            '<requirement>',
            "{$req->code} · {$req->title}",
            $req->quote ? "Tender's words: {$req->quote}" : "What is asked: {$req->text}",
            '</requirement>',
            '<chosen_proof>',
            "Title: {$doc->title} ({$doc->category->value})",
            isset($reading['kind']) ? "Read as: {$reading['kind']}" : null,
            ($reading['summary'] ?? $doc->summary) ? 'Facts: '.($reading['summary'] ?? $doc->summary) : 'No summary: only the title is known.',
            $doc->issuer ? "Issued by: {$doc->issuer}" : null,
            $doc->expires_at ? 'Expires: '.$doc->expires_at->toDateString() : null,
            $notes !== '' ? "Check warnings: {$notes}" : null,
            '</chosen_proof>',
            "The bid manager's reason: {$why}",
        ]));

        [$json, $in, $out] = $this->ask(self::SYSTEM, $content, self::object([
            'supports' => ['type' => 'string', 'enum' => ['yes', 'partly', 'no', 'unclear']],
            'reason' => ['type' => 'string'],
            'confidence' => ['type' => 'integer'],
        ]), 2000, 'low');

        return [
            'supports' => in_array($json['supports'] ?? null, ['yes', 'partly', 'no', 'unclear'], true) ? $json['supports'] : 'unclear',
            'reason' => Str::limit(trim((string) ($json['reason'] ?? '')), 400, '…'),
            'confidence' => max(0, min(100, (int) ($json['confidence'] ?? 50))),
            'cost_usd' => self::cost($in, $out),
        ];
    }
}
