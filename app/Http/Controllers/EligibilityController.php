<?php

namespace App\Http\Controllers;

use App\Enums\AssessmentStatus;
use App\Enums\AuditCategory;
use App\Models\Assessment;
use App\Models\CompanyProfile;
use App\Models\EligibilityRun;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\AuditLog;
use App\Support\Eligibility\EligibilityRunner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** M4: the eligibility check of a real tender (ELG-*, EVD-*). */
class EligibilityController extends Controller
{
    public function index(string $tender, EligibilityRunner $runner): Response
    {
        $tender = Tender::with(['creator', 'documents' => fn ($q) => $q->withoutText()])->findOrFail($tender);
        $run = $runner->latestRun($tender);
        $requirements = Requirement::confirmed()->where('tender_id', $tender->id)->get(['id', 'version']);

        return Inertia::render('tenders/live/eligibility', [
            'tender' => $tender->toFrontend(),
            'rows' => $run !== null ? $runner->rows($run) : [],
            'confirmedCount' => $requirements->count(),
            // What can be attached as proof when a person sets a result.
            'vaultDocuments' => VaultDocument::current()->orderBy('title')->get(['id', 'title', 'category'])
                ->map(fn (VaultDocument $d) => ['id' => $d->id, 'title' => $d->title, 'category' => $d->category->value])->values(),
            'run' => $run === null ? null : [
                'id' => $run->id,
                'verdict' => $run->verdict,
                'score' => $run->score,
                // Only the public notice was read when it ran: the score is capped until the pack is added.
                'packMissing' => $run->pack_missing,
                'packCap' => EligibilityRunner::PACK_MISSING_CAP,
                'at' => $run->created_at->toIso8601ZuluString(),
                'by' => $run->runner->name ?? 'Former member',
                // Something it used has changed since: suggest running it again.
                'outdated' => $this->outdated($tender, $run, $requirements),
            ],
        ]);
    }

    public function run(Request $request, string $tender, EligibilityRunner $runner): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $tender = Tender::findOrFail($tender);

        /** @var User $user */
        $user = $request->user();
        $run = $runner->run($tender, $user);

        return to_route('tenders.eligibility', $tender->id)
            ->with('success', 'Eligibility checked: '.EligibilityRunner::verdictLabel($run->verdict).'.');
    }

    public function override(Request $request, string $tender, string $assessment, EligibilityRunner $runner): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $data = $request->validate([
            'status' => ['required', Rule::enum(AssessmentStatus::class)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'evidence_id' => ['nullable', 'uuid'],
        ], ['reason.required' => 'Say why you are changing the result.']);

        $a = $this->assessment($tender, $assessment);
        $status = AssessmentStatus::from($data['status']);

        // Saying it is met needs proof someone can open, not just a sentence.
        $evidence = isset($data['evidence_id']) ? VaultDocument::current()->find($data['evidence_id']) : null;
        if (isset($data['evidence_id']) && $evidence === null) {
            throw ValidationException::withMessages(['evidence_id' => 'That document isn’t in your Evidence vault.']);
        }
        if ($evidence === null && $a->requirement->needsEvidenceFor($status)) {
            throw ValidationException::withMessages([
                'evidence_id' => 'Attach the proof from your Evidence vault: a case study, contract, reference, policy or certificate.',
            ]);
        }

        /** @var User $user */
        $user = $request->user();
        $runner->override($a, $status, $data['reason'], $user, $evidence);

        // Job 5: say straight away when AI thinks the chosen proof doesn't support it.
        $proof = $a->fresh()?->override['proofCheck'] ?? null;
        if (is_array($proof) && in_array($proof['supports'], ['no', 'partly'], true)) {
            return back()->with('error', 'Result changed, but check the proof: '.$proof['reason']);
        }

        return back()->with('success', 'Result changed.');
    }

    public function review(Request $request, string $tender, string $assessment): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $a = $this->assessment($tender, $assessment);
        $a->forceFill(['reviewed' => ! $a->reviewed])->save();

        AuditLog::record(
            AuditCategory::Assessment,
            $a->reviewed ? 'reviewed the result for' : 'marked as not reviewed',
            "{$a->requirement->code} · {$a->requirement->title}",
            $a->status->label(),
            $a,
            $request->user(),
            $a->requirement->tender_id,
        );

        return back();
    }

    /** Only assessments from the latest run of this tender can be changed. */
    private function assessment(string $tender, string $assessment): Assessment
    {
        $tender = Tender::findOrFail($tender);
        $run = app(EligibilityRunner::class)->latestRun($tender);
        abort_if($run === null, 404);

        return Assessment::with('requirement')->where('run_id', $run->id)->findOrFail($assessment);
    }

    /**
     * @param  Collection<int, Requirement>  $requirements
     */
    private function outdated(Tender $tender, EligibilityRun $run, $requirements): bool
    {
        $used = $run->assessments->pluck('requirement_version', 'requirement_id');
        $now = $requirements->pluck('version', 'id');

        return $tender->version !== $run->tender_version
            // The tender pack was added since: check again for a full result.
            || ($run->pack_missing && ! EligibilityRunner::packMissing($tender))
            || CompanyProfile::value('version') !== $run->profile_version
            || $used->sortKeys()->all() !== $now->sortKeys()->all()
            || EligibilityRunner::vaultFingerprint(VaultDocument::current()->get()) !== $run->vault_fingerprint;
    }
}
