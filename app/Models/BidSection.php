<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A part of the written bid, answering one or more requirements (BID-01, BID-03).
 *
 * @property string $id
 * @property string $tender_id
 * @property string $title
 * @property list<string> $requirement_ids
 * @property string|null $body
 * @property array{missing: list<string>, commitments: list<string>, unknownCitations: list<string>, overLimit: bool, declareAi: string|null, words: int, costUsd: float, at: string}|null $ai_draft what "Draft with AI" found (job 6)
 * @property int|null $word_limit
 * @property string $status
 * @property string|null $assignee
 * @property int $position
 * @property Carbon $updated_at
 * @property-read Collection<int, BidSectionVersion> $versions
 */
class BidSection extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    public const STATUSES = ['not_started' => 'Not started', 'drafting' => 'Drafting', 'in_review' => 'In review', 'complete' => 'Complete'];

    protected $fillable = ['tender_id', 'title', 'requirement_ids', 'body', 'ai_draft', 'word_limit', 'status', 'assignee', 'position'];

    protected function casts(): array
    {
        return ['requirement_ids' => 'array', 'ai_draft' => 'array', 'word_limit' => 'integer', 'position' => 'integer'];
    }

    /** @return HasMany<BidSectionVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(BidSectionVersion::class, 'section_id')->latest('created_at')->latest('id');
    }

    /**
     * Shape of `BidSection` in resources/js/types/ebis.ts. Citations are the
     * [Fact] markers in the text; claim checks (BID-04) need AI and are not run.
     *
     * @return array<string, mixed>
     */
    public function toFrontend(): array
    {
        return array_filter([
            'id' => $this->id,
            'title' => $this->title,
            'requirementIds' => $this->requirement_ids,
            'body' => $this->body ?? '',
            'wordLimit' => $this->word_limit,
            'status' => $this->status,
            'citations' => [],
            'warnings' => $this->aiWarnings(),
            'assignee' => $this->assignee,
        ], fn ($v) => $v !== null);
    }

    /**
     * What "Draft with AI" flagged, shown in the Checks panel. A flag goes once the text no
     * longer has it (the made-up citation is gone, the TO ADD placeholders are filled in).
     *
     * @return list<array{id: string, excerpt: string, message: string, severity: string}>
     */
    private function aiWarnings(): array
    {
        $d = $this->ai_draft;
        if ($d === null) {
            return [];
        }
        $body = (string) $this->body;
        $words = trim($body) === '' ? 0 : count(preg_split('/\s+/u', trim($body)) ?: []);
        $out = [];

        foreach ($d['unknownCitations'] as $i => $c) {
            if (str_contains($body, "[{$c}]")) {
                $out[] = ['id' => "ai-cite-{$i}", 'excerpt' => "[{$c}]", 'severity' => 'error',
                    'message' => 'No document in your vault is called this. Cite a real document, or remove the claim.'];
            }
        }
        if (str_contains(mb_strtoupper($body), '[TO ADD')) {
            foreach ($d['missing'] as $i => $m) {
                $out[] = ['id' => "ai-missing-{$i}", 'excerpt' => $m, 'severity' => 'warning',
                    'message' => 'ProcurPilot found no evidence for this. Add it to the vault or write it in, or this answer may score low.'];
            }
        }
        foreach ($d['commitments'] as $i => $c) {
            $out[] = ['id' => "ai-promise-{$i}", 'excerpt' => $c, 'severity' => 'warning',
                'message' => 'A promise in your bid. Make sure the company will keep it.'];
        }
        if ($this->word_limit !== null && $words > $this->word_limit) {
            $out[] = ['id' => 'ai-words', 'excerpt' => "{$words} words", 'severity' => 'warning',
                'message' => "Over the {$this->word_limit}-word limit. Evaluators may stop reading at the limit."];
        }
        if ($d['declareAi'] !== null) {
            $out[] = ['id' => 'ai-declare', 'excerpt' => $d['declareAi'], 'severity' => 'warning',
                'message' => 'This tender asks bidders to declare their use of AI. ProcurPilot drafts with AI, so say so where the tender asks.'];
        }

        return $out;
    }
}
