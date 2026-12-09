<?php

namespace App\Support\Requirements;

use App\Enums\AuditCategory;
use App\Enums\ExtractionStatus;
use App\Enums\RequirementCategory;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Models\User;
use App\Support\Ai\TenderReader;
use App\Support\Ai\TenderReading;
use App\Support\AuditLog;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A tender's requirements (TUN-01/02/03): suggestions found in the text, ones the
 * user adds, edits (versioned) and removes. Every change to a confirmed requirement
 * goes to the activity log.
 */
class RequirementBook
{
    public function __construct(private RequirementFinder $finder, private TenderReader $reader) {}

    /**
     * Suggestions from one document's text. Claude reads it when AI is on; if AI is off,
     * the document is too long, or the reading fails, the keyword rules are used instead.
     * A sentence already suggested, confirmed or dismissed for this tender is not suggested again.
     *
     * @return int How many were added
     */
    public function suggestFrom(TenderDocument $doc): int
    {
        if (! in_array($doc->extraction_status, [ExtractionStatus::Done, ExtractionStatus::Partial], true)) {
            return 0;
        }

        $text = TenderDocument::whereKey($doc->id)->value('extracted_text');
        if (! is_string($text) || $text === '') {
            return 0;
        }

        $reading = $this->readWithAi($doc, $text);
        if ($reading !== null) {
            // The keyword suggestions for this document were mostly noise; the AI reading replaces them.
            Requirement::suggested()->where('document_id', $doc->id)->where('origin', 'found')->delete();

            return $this->store($doc, array_map(fn (array $r) => [$r['requirement'], 'ai', $r['confidence'], $r['reason']], $reading->requirements));
        }

        return $this->store($doc, array_map(fn (FoundRequirement $f) => [$f, 'found', null, null], $this->finder->find($text)));
    }

    /** Null when AI is off or can't read it; what went wrong is kept on the document. */
    private function readWithAi(TenderDocument $doc, string $text): ?TenderReading
    {
        if (! $this->reader->enabled()) {
            return null;
        }
        if (! $this->reader->fits($text)) {
            $doc->forceFill(['ai_reading' => ['error' => 'Too long for ProcurPilot to read in full; the keyword rules read it instead.', 'read_at' => now()->toIso8601ZuluString()]])->save();

            return null;
        }

        try {
            $reading = $this->reader->read($doc->tender, $doc->name, $text);
        } catch (Throwable $e) {
            report($e);
            $doc->forceFill(['ai_reading' => ['error' => 'ProcurPilot could not read it; the keyword rules read it instead.', 'read_at' => now()->toIso8601ZuluString()]])->save();

            return null;
        }

        $doc->forceFill(['ai_reading' => $reading->summary])->save();

        return $reading;
    }

    /**
     * @param  list<array{0: FoundRequirement, 1: string, 2: int|null, 3: string|null}>  $found
     */
    private function store(TenderDocument $doc, array $found): int
    {
        /** @var array<string, true> $seen */
        $seen = array_fill_keys(
            Requirement::withTrashed()->where('tender_id', $doc->tender_id)->whereNotNull('quote_hash')->pluck('quote_hash')->all(),
            true,
        );
        $added = 0;

        foreach ($found as [$f, $origin, $confidence, $reason]) {
            $hash = Requirement::hashQuote($f->hashSource());
            if (isset($seen[$hash])) {
                continue;
            }
            $seen[$hash] = true;

            Requirement::create([
                'ai_confidence' => $confidence,
                'ai_reason' => $reason,
                'tender_id' => $doc->tender_id,
                'title' => $f->title,
                'text' => $f->text,
                'category' => $f->category,
                'topic' => $f->topic,
                'document_id' => $doc->id,
                'page' => $f->page,
                'section' => $f->section,
                'quote' => $f->quote,
                'check_rule' => $f->check,
                'weight' => $f->weight,
                'origin' => $origin,
                'quote_hash' => $hash,
            ]);
            $added++;
        }

        return $added;
    }

    /**
     * A requirement the user typed. It is confirmed straight away.
     *
     * @param  array<string, mixed>  $data
     */
    public function add(Tender $tender, array $data, User $by): Requirement
    {
        return DB::transaction(function () use ($tender, $data, $by) {
            $category = RequirementCategory::from($data['category']);
            $req = Requirement::create([
                ...$data,
                'tender_id' => $tender->id,
                'code' => $this->nextCode($tender, $category),
                'origin' => 'manual',
                'quote_hash' => isset($data['quote']) && $data['quote'] !== '' ? Requirement::hashQuote($data['quote']) : null,
                'confirmed_at' => now(),
                'confirmed_by' => $by->getKey(),
                'created_by' => $by->getKey(),
            ]);

            AuditLog::record(AuditCategory::Requirements, 'added a requirement to', $tender->label(), "{$req->code} · {$req->title}", $req, $by, $tender->id);

            return $req;
        });
    }

    /**
     * @param  list<Requirement>  $suggestions
     */
    public function confirm(Tender $tender, array $suggestions, User $by): int
    {
        return DB::transaction(function () use ($tender, $suggestions, $by) {
            $codes = [];
            foreach ($suggestions as $req) {
                if ($req->confirmed_at !== null) {
                    continue;
                }
                $req->forceFill([
                    'code' => $this->nextCode($tender, $req->category),
                    'confirmed_at' => now(),
                    'confirmed_by' => $by->getKey(),
                ])->save();
                $codes[] = $req->code;
            }

            if ($codes !== []) {
                AuditLog::record(
                    AuditCategory::Requirements,
                    count($codes) === 1 ? 'confirmed a requirement on' : 'confirmed '.count($codes).' requirements on',
                    $tender->label(),
                    implode(', ', $codes),
                    $tender,
                    $by,
                    $tender->id,
                );
            }

            return count($codes);
        });
    }

    /**
     * TUN-03: edits bump the version and record what changed, and why. The tender's own
     * words and where they are can't be changed on a requirement read from the tender.
     * A change that makes it easier to pass only waits for an owner, unless an owner makes it.
     *
     * @param  array<string, mixed>  $data
     * @return 'saved'|'pending'|'unchanged'
     */
    public function update(Requirement $req, array $data, User $by, string $reason, bool $canApprove): string
    {
        if ($req->sourceLocked()) {
            unset($data['document_id'], $data['page'], $data['section'], $data['quote']);
        }

        $probe = (clone $req)->fill($data);
        $changed = array_keys($probe->getDirty());
        if ($changed === []) {
            return 'unchanged';
        }

        if (! $canApprove && $req->isWeakenedBy($data)) {
            DB::transaction(function () use ($req, $data, $changed, $by, $reason) {
                $req->forceFill(['pending_change' => [
                    'data' => array_intersect_key($data, array_flip($changed)),
                    'reason' => $reason,
                    'by' => $by->name,
                    'by_id' => $by->getKey(),
                    'at' => now()->toIso8601ZuluString(),
                ]])->save();
                AuditLog::record(AuditCategory::Requirements, 'asked an owner to approve a change to', $this->label($req), "“{$reason}”", $req, $by, $req->tender_id);
            });

            return 'pending';
        }

        $this->apply($req, $data, $by, $reason);

        return 'saved';
    }

    /** An owner approves a waiting change: it is applied as the person who asked for it, and both are logged. */
    public function approve(Requirement $req, User $owner): void
    {
        $pending = $req->pending_change;
        if ($pending === null) {
            return;
        }

        DB::transaction(function () use ($req, $owner, $pending) {
            $asker = User::find($pending['by_id']) ?? $owner;
            $req->forceFill(['pending_change' => null])->save();
            AuditLog::record(AuditCategory::Requirements, 'approved the change to', $this->label($req), "Asked by {$pending['by']}: “{$pending['reason']}”", $req, $owner, $req->tender_id);

            if ($pending['remove'] ?? false) {
                $this->remove($req, $asker);
            } else {
                $this->apply($req, $pending['data'] ?? [], $asker, $pending['reason']);
            }
        });
    }

    public function reject(Requirement $req, User $owner): void
    {
        $pending = $req->pending_change;
        if ($pending === null) {
            return;
        }

        DB::transaction(function () use ($req, $owner, $pending) {
            $req->forceFill(['pending_change' => null])->save();
            AuditLog::record(AuditCategory::Requirements, 'turned down the change to', $this->label($req), "Asked by {$pending['by']}: “{$pending['reason']}”", $req, $owner, $req->tender_id);
        });
    }

    /** Removing a mandatory requirement is the biggest weakening of all, so it waits for an owner too. */
    public function requestRemoval(Requirement $req, User $by, string $reason): void
    {
        DB::transaction(function () use ($req, $by, $reason) {
            $req->forceFill(['pending_change' => [
                'remove' => true,
                'reason' => $reason,
                'by' => $by->name,
                'by_id' => $by->getKey(),
                'at' => now()->toIso8601ZuluString(),
            ]])->save();
            AuditLog::record(AuditCategory::Requirements, 'asked an owner to approve removing', $this->label($req), "“{$reason}”", $req, $by, $req->tender_id);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function apply(Requirement $req, array $data, User $by, string $reason): void
    {
        DB::transaction(function () use ($req, $data, $by, $reason) {
            $before = $req->only(array_keys($data));
            // Keep how it first read, so everyone can see what a person changed.
            $asRead = $req->as_read ?? ['title' => $req->title, 'category' => $req->category->value, 'check_rule' => $req->check_rule];
            $req->fill($data);
            $changed = array_keys($req->getDirty());
            if ($changed === []) {
                return;
            }
            $req->forceFill(['as_read' => $asRead, 'edit_reason' => $reason, 'edited_by' => $by->getKey(), 'edited_at' => now()]);

            // A new category means a new code (M-02 becoming S-03).
            if (in_array('category', $changed, true) && $req->confirmed_at !== null) {
                $req->code = $this->nextCode($req->tender, $req->category);
            }
            $req->version++;
            $req->save();

            if ($req->confirmed_at !== null) {
                $detail = in_array('title', $changed, true)
                    ? "“{$before['title']}” → “{$req->title}”"
                    : 'Changed '.implode(', ', array_map(fn (string $c) => str_replace(['_rule', '_'], ['', ' '], $c), $changed));
                AuditLog::record(AuditCategory::Requirements, 'edited requirement', "{$req->code} · {$req->title}", "{$detail} · “{$reason}”", $req, $by, $req->tender_id);
            }
        });
    }

    /** "M-01 · Title", or just the title for a suggestion that has no code yet. */
    private function label(Requirement $req): string
    {
        return $req->code !== null ? "{$req->code} · {$req->title}" : $req->title;
    }

    /** Dismissing a suggestion, or removing a confirmed requirement (logged). */
    public function remove(Requirement $req, User $by): void
    {
        DB::transaction(function () use ($req, $by) {
            $req->delete();
            if ($req->confirmed_at !== null) {
                AuditLog::record(AuditCategory::Requirements, 'removed requirement', "{$req->code} · {$req->title}", null, $req, $by, $req->tender_id);
            }
        });
    }

    /** M-01, M-02 … per category; numbers are never reused, even after a removal. */
    private function nextCode(Tender $tender, RequirementCategory $category): string
    {
        $prefix = $category->prefix();
        $used = Requirement::withTrashed()
            ->where('tender_id', $tender->id)
            ->where('code', 'like', "{$prefix}-%")
            ->pluck('code')
            ->map(fn (string $c) => (int) substr($c, 2))
            ->max() ?? 0;

        return sprintf('%s-%02d', $prefix, $used + 1);
    }
}
