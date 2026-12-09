<?php

namespace App\Support\Eligibility;

use App\Enums\AssessmentStatus;
use App\Enums\AuditCategory;
use App\Enums\GapSeverity;
use App\Enums\RequirementCategory;
use App\Enums\TenderStage;
use App\Models\Assessment;
use App\Models\CompanyProfile;
use App\Models\EligibilityRun;
use App\Models\Gap;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\EligibilityJudge;
use App\Support\Ai\ProofChecker;
use App\Support\AuditLog;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Runs the eligibility check for a tender (M4) and keeps its gaps up to date (M5).
 *
 * Every run is kept with the tender, profile and requirement versions it used
 * (EVD-04). A user's status on a requirement carries over to the next run while
 * the requirement is unchanged, so judgement calls are not lost.
 */
class EligibilityRunner
{
    public function run(Tender $tender, User $by): EligibilityRun
    {
        $requirements = Requirement::confirmed()->where('tender_id', $tender->id)->get();
        if ($requirements->isEmpty()) {
            throw ValidationException::withMessages(['requirements' => 'Confirm at least one requirement before running the check.']);
        }

        $profile = CompanyProfile::first();
        $vault = VaultDocument::current()->with('facts')->get();
        $checker = new EligibilityChecker($profile, $vault, $tender->deadline);
        $lastRun = $this->latestRun($tender);
        $previous = $lastRun?->assessments->keyBy('requirement_id') ?? collect();
        $fingerprint = self::vaultFingerprint($vault);

        // Rules first; then Claude judges what no rule can check (job 4).
        $outcomes = $requirements->mapWithKeys(fn (Requirement $r) => [$r->id => $checker->check($r)])->all();
        [$outcomes, $confidence, $cost] = $this->judgeWithAi($tender, $requirements, $outcomes, $previous, $lastRun, $profile, $vault, $fingerprint);

        return DB::transaction(function () use ($tender, $by, $requirements, $profile, $outcomes, $confidence, $cost, $previous, $fingerprint) {
            $run = EligibilityRun::create([
                'tender_id' => $tender->id,
                'tender_version' => $tender->version,
                'profile_version' => $profile?->version,
                'vault_fingerprint' => $fingerprint,
                'verdict' => 'conditional',
                'score' => 0,
                'ai_cost_usd' => $cost,
                'pack_missing' => self::packMissing($tender),
                'run_by' => $by->getKey(),
            ]);

            foreach ($requirements as $req) {
                $outcome = $outcomes[$req->id];
                $before = $previous->get($req->id);
                // Keep the user's own call while the requirement hasn't changed.
                $kept = $before?->override !== null && $before->requirement_version === $req->version;

                $assessment = $run->assessments()->create([
                    'requirement_id' => $req->id,
                    'requirement_version' => $req->version,
                    'status' => $kept ? $before->status : $outcome->status,
                    'method' => $outcome->method,
                    'confidence' => $confidence[$req->id] ?? null,
                    'summary' => $outcome->summary,
                    'reasoning' => $outcome->reasoning,
                    'facts' => $outcome->facts,
                    'stale' => $outcome->stale,
                    'override' => $kept ? $before->override : null,
                    'reviewed' => $kept || ($before?->reviewed && $before->status === $outcome->status && $before->requirement_version === $req->version),
                ]);
                $this->syncGap($tender, $req, $assessment, $outcome->fix);
            }

            $this->score($run);

            if (in_array($tender->stage, [TenderStage::Intake, TenderStage::Extraction, TenderStage::Requirements], true)) {
                $tender->forceFill(['stage' => TenderStage::Eligibility])->save();
            }

            $counts = $run->assessments->countBy(fn (Assessment $a) => $a->status->label());
            AuditLog::record(
                AuditCategory::Assessment,
                'ran the eligibility check for',
                $tender->label(),
                self::verdictLabel($run->verdict).' · '.$counts->map(fn ($n, $label) => "{$n} {$label}")->implode(', '),
                $run,
                $by,
                $tender->id,
            );

            return $run;
        });
    }

    /**
     * Job 4: Claude judges the requirements no rule can check. A result judged last time is
     * reused while the requirement, the profile and the vault are unchanged, so "check again"
     * only pays for what changed. A person's own call is never sent. If AI is off or fails,
     * those requirements stay "Needs your judgement".
     *
     * @param  Collection<int, Requirement>  $requirements
     * @param  array<string, Outcome>  $outcomes
     * @param  Collection<string, Assessment>  $previous
     * @param  Collection<int, VaultDocument>  $vault
     * @return array{0: array<string, Outcome>, 1: array<string, int>, 2: float|null}
     */
    private function judgeWithAi(Tender $tender, Collection $requirements, array $outcomes, Collection $previous, ?EligibilityRun $lastRun, ?CompanyProfile $profile, Collection $vault, string $fingerprint): array
    {
        $judge = app(EligibilityJudge::class);
        $confidence = [];
        $unchanged = $lastRun !== null && $lastRun->vault_fingerprint === $fingerprint && $lastRun->profile_version === $profile?->version;

        $ask = collect();
        foreach ($requirements as $req) {
            if ($outcomes[$req->id]->method !== 'user') {
                continue;
            }
            $before = $previous->get($req->id);
            if ($before?->override !== null && $before->requirement_version === $req->version) {
                continue;
            }
            if ($unchanged && $before?->method === 'ai' && $before->requirement_version === $req->version) {
                $gap = Gap::where('tender_id', $tender->id)->where('requirement_id', $req->id)->first();
                $outcomes[$req->id] = new Outcome($before->status, $before->summary, $before->reasoning, 'ai', $before->facts, $before->stale,
                    $gap !== null ? array_filter(['remedy' => $gap->remedy, 'days' => $gap->time_to_close_days, 'evidence' => $gap->evidence]) : null);
                $confidence[$req->id] = $before->confidence ?? 0;

                continue;
            }
            $ask->push($req);
        }

        if ($ask->isEmpty() || ! $judge->enabled()) {
            return [$outcomes, $confidence, null];
        }

        try {
            $judged = $judge->judge($tender, $ask, $profile, $vault);
        } catch (Throwable $e) {
            report($e);

            return [$outcomes, $confidence, null];
        }

        return [array_replace($outcomes, $judged['outcomes']), $confidence + $judged['confidence'], $judged['cost_usd']];
    }

    /** ELG-06: a user sets the status, with a reason. Logged with before → after. */
    /** `$evidence` is the vault document the user points to as proof (required for Met unless the line is background). */
    public function override(Assessment $assessment, AssessmentStatus $status, string $reason, User $by, ?VaultDocument $evidence = null): void
    {
        $proofCheck = $this->checkProof($assessment, $status, $reason, $evidence);

        DB::transaction(function () use ($assessment, $status, $reason, $by, $evidence, $proofCheck) {
            $from = $assessment->status;
            $assessment->forceFill([
                'status' => $status,
                'reviewed' => true,
                'override' => array_filter([
                    'previousStatus' => $assessment->override['previousStatus'] ?? $from->value,
                    'reason' => $reason,
                    'by' => $by->name,
                    'at' => now()->toIso8601ZuluString(),
                    'evidence' => $evidence === null ? null : ['id' => $evidence->id, 'title' => $evidence->title, 'category' => $evidence->category->value],
                    // Job 5: does the chosen proof really support it? Shown next to the decision; never blocks it.
                    'proofCheck' => $proofCheck,
                ], fn ($v) => $v !== null),
            ])->save();

            $req = $assessment->requirement;
            $tender = $req->tender;
            $existing = Gap::where('tender_id', $tender->id)->where('requirement_id', $req->id)->first();
            $this->syncGap($tender, $req, $assessment, $existing !== null ? [
                'remedy' => $existing->remedy, 'days' => $existing->time_to_close_days, 'evidence' => $existing->evidence,
            ] : ['remedy' => 'Close this before the deadline.', 'days' => 5]);
            $this->score(EligibilityRun::findOrFail($assessment->run_id));

            AuditLog::record(
                AuditCategory::Override,
                'overrode the result for',
                "{$req->code} · {$req->title}",
                "{$from->label()} → {$status->label()} · “{$reason}”".($evidence !== null ? " · proof: {$evidence->title}" : ''),
                $assessment,
                $by,
                $tender->id,
            );
        });
    }

    /**
     * Job 5: Claude checks the document a person chose as proof for Met or Partially met.
     *
     * @return array{supports: string, reason: string, confidence: int}|null null when AI is off, fails, or there is nothing to check
     */
    private function checkProof(Assessment $assessment, AssessmentStatus $status, string $reason, ?VaultDocument $evidence): ?array
    {
        $checker = app(ProofChecker::class);
        if ($evidence === null || ! in_array($status, [AssessmentStatus::Met, AssessmentStatus::PartiallyMet], true) || ! $checker->enabled()) {
            return null;
        }

        try {
            $result = $checker->check($assessment->requirement, $evidence, $reason);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        return ['supports' => $result['supports'], 'reason' => $result['reason'], 'confidence' => $result['confidence']];
    }

    public function latestRun(Tender $tender): ?EligibilityRun
    {
        return EligibilityRun::where('tender_id', $tender->id)->latest('created_at')->latest('id')->with('assessments')->first();
    }

    /**
     * EligibilityRow shapes (resources/js/types/ebis.ts) for the latest run.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(EligibilityRun $run): array
    {
        $assessments = $run->assessments()->with(['requirement.document', 'requirement.editor'])->get();
        $gaps = Gap::where('tender_id', $run->tender_id)->get()->keyBy('requirement_id');

        return array_values($assessments->map(fn (Assessment $a) => array_filter([
            'requirement' => $a->requirement->toFrontend(),
            'assessment' => $a->toFrontend(),
            'gap' => $gaps->get($a->requirement_id)?->toFrontend(),
        ], fn ($v) => $v !== null))->all());
    }

    /**
     * GAP-01…04: one gap per requirement that isn't met, kept across runs. A
     * requirement that is now met closes its gap.
     *
     * @param  array{remedy: string, days: int, evidence?: array<string, string>|null}|null  $fix
     */
    private function syncGap(Tender $tender, Requirement $req, Assessment $a, ?array $fix): void
    {
        $gap = Gap::where('tender_id', $tender->id)->where('requirement_id', $req->id)->first();

        if ($a->status === AssessmentStatus::Met) {
            if ($gap !== null && $gap->status !== 'closed') {
                $gap->forceFill(['status' => 'closed', 'status_changed_at' => now(), 'status_changed_by' => null])->save();
            }

            return;
        }

        $days = $fix['days'] ?? 5;
        $daysLeft = self::workingDaysUntil($tender->deadline);
        $severity = match (true) {
            $req->category !== RequirementCategory::Mandatory => $a->status === AssessmentStatus::NotMet ? GapSeverity::Fixable : GapSeverity::Minor,
            // GAP-02: mandatory and can't realistically be closed in time.
            $days > $daysLeft => GapSeverity::Blocker,
            default => GapSeverity::Fixable,
        };

        $attributes = [
            'severity' => $severity,
            'title' => $req->title,
            'description' => $a->summary.'. '.$a->reasoning,
            'remedy' => $fix['remedy'] ?? 'Close this before the deadline.',
            'time_to_close_days' => $days,
            'evidence' => $fix['evidence'] ?? null,
        ];

        if ($gap === null) {
            Gap::create([...$attributes, 'tender_id' => $tender->id, 'requirement_id' => $req->id, 'status' => 'open']);

            return;
        }

        // A gap the check closed itself reopens when the requirement fails again, and so does a
        // pass/fail gap someone closed without proving the requirement.
        $reopen = $gap->status === 'closed' && ($gap->status_changed_by === null || $req->category === RequirementCategory::Mandatory);
        $gap->fill($attributes + ($reopen ? ['status' => 'open', 'status_changed_at' => now()] : []))->save();
    }

    private function score(EligibilityRun $run): void
    {
        $run->load('assessments.requirement');
        $mandatory = $run->assessments->filter(fn (Assessment $a) => $a->requirement->category === RequirementCategory::Mandatory);
        $count = fn (AssessmentStatus $s) => $mandatory->filter(fn (Assessment $a) => $a->status === $s)->count();

        $total = $mandatory->count();
        $score = $total > 0 ? (int) round((($count(AssessmentStatus::Met) + $count(AssessmentStatus::PartiallyMet) * 0.5) / $total) * 100) : 0;
        $verdict = match (true) {
            $count(AssessmentStatus::NotMet) > 0 => 'does_not_qualify',
            $count(AssessmentStatus::PartiallyMet) + $count(AssessmentStatus::Unknown) > 0 => 'conditional',
            default => 'qualifies',
        };
        // Without the tender pack only the requirements people added were checked: never a full pass.
        if ($run->pack_missing) {
            $score = min($score, self::PACK_MISSING_CAP);
            $verdict = $verdict === 'qualifies' ? 'conditional' : $verdict;
        }

        $run->forceFill(['score' => $score, 'verdict' => $verdict])->save();
    }

    /**
     * Which documents are in the vault and their expiry dates: everything a check
     * reads from it. A different fingerprint means the vault changed since.
     *
     * @param  Collection<int, VaultDocument>  $vault
     */
    public static function vaultFingerprint(Collection $vault): string
    {
        return sha1($vault->map(fn (VaultDocument $d) => $d->id.'@'.$d->expires_at?->toDateString().'#'.$d->title)->sort()->implode('|'));
    }

    /** The highest score a check can give before the tender pack is added. */
    public const PACK_MISSING_CAP = 50;

    /**
     * Picked from a public feed and nothing added since: only the advert was read, so the
     * real requirements (in the pack on the buyer's portal) are unknown.
     */
    public static function packMissing(Tender $tender): bool
    {
        return $tender->source_url !== null && $tender->documents()->count() <= 1;
    }

    public static function verdictLabel(string $verdict): string
    {
        return ['qualifies' => 'Qualifies', 'conditional' => 'Not confirmed yet', 'does_not_qualify' => 'Does not qualify yet'][$verdict] ?? $verdict;
    }

    /** Monday to Friday between now and the deadline. */
    public static function workingDaysUntil(Carbon $deadline): int
    {
        $from = now()->startOfDay();
        if ($deadline->lte($from)) {
            return 0;
        }

        return (int) $from->diffInWeekdays($deadline->copy()->startOfDay());
    }
}
