<?php

namespace App\Models;

use App\Enums\AssessmentStatus;
use App\Enums\RequirementCategory;
use App\Enums\RequirementTopic;
use App\Support\Tenancy\BelongsToTenant;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One thing the buyer asks for (TUN-01). `origin` is "found" for suggestions read
 * from the tender text, "manual" for ones the user typed (and "ai" later). Only
 * confirmed requirements are checked for eligibility.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $tender_id
 * @property string|null $code
 * @property string $title
 * @property string $text
 * @property RequirementCategory $category
 * @property RequirementTopic $topic
 * @property int|null $weight
 * @property string|null $document_id
 * @property int|null $page
 * @property string|null $section
 * @property string|null $quote
 * @property array<string, mixed>|null $check_rule
 * @property array{title: string, category: string, check_rule: array<string, mixed>|null}|null $as_read how it read before anyone changed it
 * @property string|null $edit_reason
 * @property int|null $edited_by
 * @property Carbon|null $edited_at
 * @property array{data?: array<string, mixed>, remove?: bool, reason: string, by: string, by_id: int, at: string}|null $pending_change a weakening change waiting for an owner
 * @property string $origin
 * @property int|null $ai_confidence how sure Claude was, 0–100 (origin "ai")
 * @property string|null $ai_reason why Claude read it as a requirement
 * @property string|null $quote_hash
 * @property Carbon|null $confirmed_at
 * @property int $version
 * @property Carbon $created_at
 * @property-read Tender $tender
 * @property-read TenderDocument|null $document
 * @property-read User|null $editor
 */
class Requirement extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $fillable = [
        'tender_id', 'code', 'title', 'text', 'category', 'topic', 'weight', 'document_id', 'page', 'section',
        'quote', 'check_rule', 'origin', 'ai_confidence', 'ai_reason', 'quote_hash', 'confirmed_at', 'confirmed_by', 'version', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'category' => RequirementCategory::class,
            'topic' => RequirementTopic::class,
            'weight' => 'integer',
            'ai_confidence' => 'integer',
            'page' => 'integer',
            'check_rule' => 'array',
            'as_read' => 'array',
            'edited_at' => 'datetime',
            'pending_change' => 'array',
            'confirmed_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<Tender, $this> */
    public function tender(): BelongsTo
    {
        return $this->belongsTo(Tender::class);
    }

    /** @return BelongsTo<TenderDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(TenderDocument::class, 'document_id')->withoutText();
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeConfirmed(Builder $query): void
    {
        $query->whereNotNull('confirmed_at');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeSuggested(Builder $query): void
    {
        $query->whereNull('confirmed_at');
    }

    /**
     * How it is proved: "document" when a rule checks it against the vault and profile,
     * "judgement" when a person decides, "background" for information only.
     * Mirrors `requirementKind()` in resources/js/lib/requirement-kind.ts.
     */
    public function kind(): string
    {
        return match (true) {
            $this->category === RequirementCategory::Informational => 'background',
            $this->check_rule !== null => 'document',
            default => 'judgement',
        };
    }

    /** A person may only say it is (partly) met with a vault document as proof, so the claim can be checked. */
    public function needsEvidenceFor(AssessmentStatus $status): bool
    {
        return in_array($status, [AssessmentStatus::Met, AssessmentStatus::PartiallyMet], true) && $this->kind() !== 'background';
    }

    /** Read from the tender: its exact words and where they are are facts, not opinions, so nobody edits them. */
    public function sourceLocked(): bool
    {
        return in_array($this->origin, ['found', 'ai'], true);
    }

    /**
     * Whether a change makes it easier to pass: a lower type (Mandatory → Scored →
     * Informational), a removed rule, or a rule changed in any way other than raising
     * its numbers. Such changes need an owner's approval.
     *
     * @param  array<string, mixed>  $data  new column values
     */
    public function isWeakenedBy(array $data): bool
    {
        $rank = fn (RequirementCategory $c) => match ($c) {
            RequirementCategory::Mandatory => 3,
            RequirementCategory::Scored => 2,
            RequirementCategory::Informational => 1,
        };
        if (isset($data['category'])) {
            $to = $data['category'] instanceof RequirementCategory ? $data['category'] : RequirementCategory::from($data['category']);
            if ($rank($to) < $rank($this->category)) {
                return true;
            }
        }

        if (! array_key_exists('check_rule', $data) || $this->check_rule === null) {
            return false;
        }
        /** @var array<string, mixed>|null $to */
        $to = $data['check_rule'];
        if ($to === null || ($to['type'] ?? null) !== ($this->check_rule['type'] ?? null)) {
            return true;
        }
        foreach ($this->check_rule as $key => $old) {
            $new = $to[$key] ?? null;
            $stronger = is_int($old) && is_int($new) && $new >= $old;
            if ($new !== $old && ! $stronger) {
                return true;
            }
        }

        return false;
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public static function hashQuote(string $quote): string
    {
        return sha1(mb_strtolower((string) preg_replace('/\s+/', ' ', trim($quote))));
    }

    /**
     * Shape of `Requirement` in resources/js/types/ebis.ts, plus the review fields.
     *
     * @return array<string, mixed>
     */
    public function toFrontend(): array
    {
        return array_filter([
            'id' => $this->id,
            'tenderId' => $this->tender_id,
            'code' => $this->code ?? '',
            'title' => $this->title,
            'text' => $this->text,
            'category' => $this->category->value,
            'topic' => $this->topic->value,
            'weight' => $this->weight,
            'source' => [
                'documentId' => $this->document_id ?? '',
                'documentName' => $this->document->name ?? '',
                'page' => $this->page ?? 0,
                'section' => $this->section,
                'quote' => $this->quote ?? '',
            ],
            'check' => $this->check_rule,
            'origin' => $this->origin,
            // Marked "Read by ProcurPilot · 92% sure" wherever it is shown.
            'ai' => $this->origin === 'ai' ? ['confidence' => $this->ai_confidence ?? 0, 'reason' => $this->ai_reason ?? ''] : null,
            'confirmed' => $this->confirmed_at !== null,
            'version' => $this->version,
            'sourceLocked' => $this->sourceLocked(),
            // Marked wherever it is shown: who changed it, why, and how it read before.
            'humanEdit' => $this->edited_at === null ? null : [
                'by' => $this->editor->name ?? 'Former member',
                'at' => $this->edited_at->toIso8601ZuluString(),
                'reason' => $this->edit_reason ?? '',
                'was' => $this->as_read === null ? null : [
                    'title' => $this->as_read['title'],
                    'category' => $this->as_read['category'],
                    'check' => $this->as_read['check_rule'],
                ],
            ],
            'pending' => $this->pending_change === null ? null : [
                'remove' => $this->pending_change['remove'] ?? false,
                'category' => $this->pending_change['data']['category'] ?? null,
                'check' => array_key_exists('check_rule', $this->pending_change['data'] ?? []) ? ($this->pending_change['data']['check_rule'] ?? ['type' => 'judgement']) : null,
                'reason' => $this->pending_change['reason'],
                'by' => $this->pending_change['by'],
                'at' => $this->pending_change['at'],
            ],
        ], fn ($v) => $v !== null);
    }
}
