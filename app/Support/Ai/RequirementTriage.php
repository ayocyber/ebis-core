<?php

namespace App\Support\Ai;

use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\VaultDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Help me choose": Claude sorts the suggested requirements of a tender so a person can
 * confirm the right ones in one go. It finds the tender's lots, says which suit this
 * company, and tags each suggestion with its lot, a duplicate it repeats, or why it isn't
 * a requirement at all. Which ones to confirm is then worked out here (decide()), so
 * changing the chosen lots costs nothing. Nothing is confirmed until a person applies it.
 */
class RequirementTriage extends ClaudeReader
{
    private const SYSTEM = <<<'TXT'
        You help a UK bid manager sort the requirements found in a tender's documents, so they confirm
        only the ones that apply to their bid. You are given the tender, the suggested requirements
        (each with an id, the buyer's words and where they were found), the company profile and the
        company's evidence vault.

        1. lots: list the tender's lots, if it has any (key like "1", "2"; name as the tender gives it).
           Empty list if the tender isn't split into lots.
        2. recommended_lots: the lots this company could credibly bid for, judged from its profile and
           evidence (sector, experience, accreditations), each with one plain sentence why. List ONLY lots
           you recommend. Respect any limit on how many lots a bidder may win or bid for.
           no_fit: when no lot (or, for a tender without lots, the tender itself) suits this company, one or
           two plain sentences why, and leave recommended_lots empty. Otherwise null.
        3. items: one per suggested requirement:
           - lot: the lot key it applies to only, or null when it applies to every bidder.
           - duplicate_of: the id of an earlier suggestion that asks the same thing for the same lot
             (e.g. the same referee rule repeated in each lot's question sheet), else null. Keep the first.
           - is_requirement: false when it is guidance, a note that something is NOT required, or
             information only, not something the bidder must do or will be scored on.
           - reason: one short sentence a bid manager understands, e.g. "Only for Lot 4 (Roofing)."

        Base everything on the documents' own words. Don't invent lots.
        TXT;

    /**
     * @param  Collection<int, Requirement>  $suggestions
     * @param  Collection<int, VaultDocument>  $vault
     * @return array{lots: list<array{key: string, name: string}>, recommended: list<array{key: string, reason: string}>, noFit: string|null, items: array<string, array{lot: string|null, duplicate_of: string|null, is_requirement: bool, reason: string}>, cost_usd: float, at: string}
     */
    public function triage(Tender $tender, Collection $suggestions, ?CompanyProfile $profile, Collection $vault): array
    {
        $list = $suggestions->map(fn (Requirement $r) => implode("\n", [
            "<suggestion id=\"{$r->id}\">",
            "{$r->title} ({$r->category->value})",
            $r->quote ? "Buyer's words: {$r->quote}" : "Asked: {$r->text}",
            'Found in: '.($r->document->name ?? 'unknown').($r->section ? ", clause {$r->section}" : ''),
            '</suggestion>',
        ]))->implode("\n");

        $content = implode("\n", [
            "<tender>{$tender->title} · buyer: {$tender->buyer_name}",
            Str::limit((string) $tender->summary, 3000),
            '</tender>',
            "<suggestions>\n{$list}\n</suggestions>",
            '<company_profile>', EligibilityJudge::profile($profile), '</company_profile>',
            '<vault>', $vault->isEmpty() ? '(empty)' : $vault->map(fn (VaultDocument $d) => EligibilityJudge::describe($d))->implode("\n"), '</vault>',
        ]);

        [$json, $in, $out] = $this->ask(self::SYSTEM, $content, self::object([
            'lots' => ['type' => 'array', 'items' => self::object(['key' => ['type' => 'string'], 'name' => ['type' => 'string']])],
            'recommended_lots' => ['type' => 'array', 'items' => self::object(['key' => ['type' => 'string'], 'reason' => ['type' => 'string']])],
            'no_fit' => ['type' => ['string', 'null']],
            'items' => ['type' => 'array', 'items' => self::object([
                'requirement_id' => ['type' => 'string'],
                'lot' => ['type' => ['string', 'null']],
                'duplicate_of' => ['type' => ['string', 'null']],
                'is_requirement' => ['type' => 'boolean'],
                'reason' => ['type' => 'string'],
            ])],
        ]), 16000, 'low');

        $ids = $suggestions->pluck('id')->all();
        $lots = [];
        foreach ((array) ($json['lots'] ?? []) as $l) {
            $key = is_array($l) ? trim((string) ($l['key'] ?? '')) : '';
            if ($key !== '' && ! isset($lots[$key])) {
                $lots[$key] = ['key' => $key, 'name' => Str::limit(trim((string) ($l['name'] ?? '')), 120, '…')];
            }
        }
        $keys = array_map('strval', array_keys($lots));
        $recommended = [];
        foreach ((array) ($json['recommended_lots'] ?? []) as $r) {
            if (is_array($r) && in_array((string) ($r['key'] ?? ''), $keys, true)) {
                $recommended[] = ['key' => (string) $r['key'], 'reason' => Str::limit(trim((string) ($r['reason'] ?? '')), 300, '…')];
            }
        }
        $items = [];
        foreach ($json['items'] ?? [] as $i) {
            $id = (string) ($i['requirement_id'] ?? '');
            if (! in_array($id, $ids, true)) {
                continue; // Only ids that were sent.
            }
            $lot = isset($i['lot']) && in_array((string) $i['lot'], $keys, true) ? (string) $i['lot'] : null;
            $dup = isset($i['duplicate_of']) && $i['duplicate_of'] !== $id && in_array($i['duplicate_of'], $ids, true) ? (string) $i['duplicate_of'] : null;
            $items[$id] = ['lot' => $lot, 'duplicate_of' => $dup, 'is_requirement' => (bool) ($i['is_requirement'] ?? true),
                'reason' => Str::limit(trim((string) ($i['reason'] ?? '')), 300, '…')];
        }

        $noFit = isset($json['no_fit']) && trim((string) $json['no_fit']) !== '' ? Str::limit(trim((string) $json['no_fit']), 400, '…') : null;
        if ($noFit !== null) {
            $recommended = []; // "Nothing fits" wins: never tick a lot it advises against.
        }

        return [
            'lots' => array_values($lots),
            'recommended' => $recommended,
            'noFit' => $noFit,
            'items' => $items,
            'cost_usd' => self::cost($in, $out),
            'at' => now()->toIso8601ZuluString(),
        ];
    }

    /**
     * Confirm or dismiss each suggestion, for the lots chosen. A duplicate is dismissed only when
     * what it repeats is kept; anything ProcurPilot didn't tag is left for the person.
     *
     * @param  array{items: array<string, array{lot: string|null, duplicate_of: string|null, is_requirement: bool, reason: string}>}  $triage
     * @param  list<string>  $lots
     * @param  list<string>  $ids  the suggestions still waiting
     * @return array<string, 'confirm'|'dismiss'>
     */
    public static function decide(array $triage, array $lots, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $t = $triage['items'][$id] ?? null;
            if ($t === null) {
                continue;
            }
            $out[$id] = ! $t['is_requirement'] || ($t['lot'] !== null && ! in_array($t['lot'], $lots, true)) ? 'dismiss' : 'confirm';
        }
        foreach ($ids as $id) {
            $dup = $triage['items'][$id]['duplicate_of'] ?? null;
            if (($out[$id] ?? null) === 'confirm' && $dup !== null && ($out[$dup] ?? null) === 'confirm') {
                $out[$id] = 'dismiss';
            }
        }

        return $out;
    }
}
