<?php

namespace App\Http\Controllers;

use App\Enums\AuditCategory;
use App\Enums\RequirementCategory;
use App\Http\Requests\Tenders\RequirementRequest;
use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\RequirementTriage;
use App\Support\AuditLog;
use App\Support\Requirements\RequirementBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * A real tender's requirements (TUN-01/02/03): suggestions found in its text, and
 * the confirmed list that the eligibility check uses.
 */
class RequirementController extends Controller
{
    public function index(string $tender): Response
    {
        $tender = Tender::with(['creator', 'documents' => fn ($q) => $q->withoutText()])->findOrFail($tender);
        $all = Requirement::with(['document', 'editor'])->where('tender_id', $tender->id)->get();

        $confirmed = $all->whereNotNull('confirmed_at')
            ->sortBy(fn (Requirement $r) => [array_search($r->category->value, ['mandatory', 'scored', 'informational'], true), $r->code])
            ->values();
        $suggested = $all->whereNull('confirmed_at')
            ->sortBy(fn (Requirement $r) => [$r->document->name ?? '', $r->page ?? 0, $r->created_at])
            ->values();

        return Inertia::render('tenders/live/requirements', [
            'tender' => $tender->toFrontend(),
            'requirements' => $confirmed->map->toFrontend()->values(),
            'suggestions' => $suggested->map->toFrontend()->values(),
            'triage' => $this->triageProps($tender, $suggested->pluck('id')->all()),
            'canTriage' => app(RequirementTriage::class)->enabled() ? true : null,
        ]);
    }

    public function store(RequirementRequest $request, string $tender, RequirementBook $book): RedirectResponse
    {
        $tender = Tender::findOrFail($tender);
        $data = $this->withValidDocument($tender, $request->toColumns());

        /** @var User $user */
        $user = $request->user();
        $req = $book->add($tender, $data, $user);

        return back()->with('success', "{$req->code} added.");
    }

    public function update(RequirementRequest $request, string $tender, string $requirement, RequirementBook $book): RedirectResponse
    {
        $tender = Tender::findOrFail($tender);
        $req = Requirement::where('tender_id', $tender->id)->findOrFail($requirement);
        $data = $this->withValidDocument($tender, $request->toColumns());

        /** @var User $user */
        $user = $request->user();
        $result = $book->update($req, $data, $user, (string) $request->validated('reason'), Gate::allows('manage-tenant'));

        return back()->with('success', match ($result) {
            'pending' => 'This makes the requirement easier to pass, so an owner needs to approve it first.',
            'unchanged' => 'Nothing changed.',
            default => 'Requirement saved.',
        });
    }

    /** An owner applies a change someone else asked for. */
    public function approve(Request $request, string $tender, string $requirement, RequirementBook $book): RedirectResponse
    {
        Gate::authorize('manage-tenant');
        $req = $this->pending($tender, $requirement);

        /** @var User $user */
        $user = $request->user();
        $book->approve($req, $user);

        return back()->with('success', 'Change approved.');
    }

    public function reject(Request $request, string $tender, string $requirement, RequirementBook $book): RedirectResponse
    {
        Gate::authorize('manage-tenant');
        $req = $this->pending($tender, $requirement);

        /** @var User $user */
        $user = $request->user();
        $book->reject($req, $user);

        return back()->with('success', 'Change turned down. The requirement stays as it was.');
    }

    private function pending(string $tender, string $requirement): Requirement
    {
        $tender = Tender::findOrFail($tender);

        return Requirement::where('tender_id', $tender->id)->whereNotNull('pending_change')->findOrFail($requirement);
    }

    /** Confirm one suggestion, or all of them when no id is given. */
    public function confirm(Request $request, string $tender, RequirementBook $book, ?string $requirement = null): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $tender = Tender::findOrFail($tender);
        $query = Requirement::suggested()->where('tender_id', $tender->id);
        $list = $requirement !== null ? [$query->findOrFail($requirement)] : $query->orderBy('created_at')->get()->all();

        /** @var User $user */
        $user = $request->user();
        $n = $book->confirm($tender, $list, $user);

        return back()->with('success', $n === 1 ? 'Requirement confirmed.' : "{$n} requirements confirmed.");
    }

    public function destroy(Request $request, string $tender, string $requirement, RequirementBook $book): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $tender = Tender::findOrFail($tender);
        $req = Requirement::where('tender_id', $tender->id)->findOrFail($requirement);

        /** @var User $user */
        $user = $request->user();

        // Removing something mandatory makes the tender easier to pass: an owner decides.
        if ($req->category === RequirementCategory::Mandatory && ! Gate::allows('manage-tenant')) {
            $reason = $request->validate(
                ['reason' => ['required', 'string', 'min:10', 'max:500']],
                ['reason.required' => 'Say why it should go. An owner will approve it.', 'reason.min' => 'Give a bit more detail (10 characters or more).'],
            )['reason'];
            $book->requestRemoval($req, $user, $reason);

            return back()->with('success', 'Removing a mandatory requirement needs an owner’s approval. They’ve been asked.');
        }

        $book->remove($req, $user);

        return back()->with('success', $req->confirmed_at !== null ? "{$req->code} removed." : 'Suggestion dismissed.');
    }

    /**
     * The source document must belong to this tender.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withValidDocument(Tender $tender, array $data): array
    {
        if (! empty($data['document_id']) && ! $tender->documents()->whereKey($data['document_id'])->exists()) {
            throw ValidationException::withMessages(['document_id' => 'Choose one of this tender’s documents.']);
        }

        return $data;
    }

    /**
     * "Help me choose": ProcurPilot sorts the suggestions (lots, duplicates, guidance). Nothing
     * is confirmed here; the page shows what it would do and the person applies it.
     */
    public function triage(Request $request, string $tender, RequirementTriage $ai): JsonResponse
    {
        Gate::authorize('edit-tenant-data');
        $tender = Tender::findOrFail($tender);
        if (! $ai->enabled()) {
            return response()->json(['message' => 'Help me choose is switched off.'], 503);
        }
        $suggestions = Requirement::suggested()->with('document')->where('tender_id', $tender->id)->orderBy('created_at')->get();
        if ($suggestions->isEmpty()) {
            return response()->json(['message' => 'There are no suggestions to sort.'], 422);
        }

        try {
            $result = $ai->triage($tender, $suggestions, CompanyProfile::first(), VaultDocument::with('facts')->get());
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'ProcurPilot couldn’t sort them just now. Try again in a minute.'], 502);
        }
        $tender->forceFill(['ai_triage' => $result])->save();

        return response()->json(['triage' => $this->triageProps($tender, $suggestions->pluck('id')->all())]);
    }

    /** Confirm and dismiss the suggestions as ProcurPilot sorted them, for the lots the person chose. */
    public function applyTriage(Request $request, string $tender, RequirementBook $book): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $tender = Tender::findOrFail($tender);
        $lots = array_values(array_map('strval', (array) $request->validate(['lots' => ['present', 'array'], 'lots.*' => ['string', 'max:20']])['lots']));
        if ($tender->ai_triage === null) {
            return back()->with('error', 'Click “Help me choose” first.');
        }

        $waiting = Requirement::suggested()->where('tender_id', $tender->id)->orderBy('created_at')->get()->keyBy('id');
        $plan = RequirementTriage::decide($tender->ai_triage, $lots, $waiting->keys()->map(fn ($k) => (string) $k)->all());
        /** @var User $user */
        $user = $request->user();
        $owner = Gate::allows('manage-tenant');

        $confirm = $waiting->only(array_keys(array_filter($plan, fn ($p) => $p === 'confirm')))->values()->all();
        $n = $book->confirm($tender, $confirm, $user);
        // Remembered so drafting can name the lots being bid for.
        $tender->forceFill(['ai_triage' => [...$tender->ai_triage, 'chosen' => $lots]])->save();
        $dismissed = 0;
        foreach (array_keys(array_filter($plan, fn ($p) => $p === 'dismiss')) as $id) {
            $req = $waiting->get($id);
            // A mandatory one is left for an owner, as when dismissing by hand.
            if ($req !== null && ($owner || $req->category !== RequirementCategory::Mandatory)) {
                $book->remove($req, $user);
                $dismissed++;
            }
        }
        AuditLog::record(AuditCategory::Requirements, 'applied ProcurPilot’s choice of requirements on', $tender->label(),
            'Lots: '.($lots === [] ? 'none' : implode(', ', $lots))."; {$n} confirmed, {$dismissed} dismissed.", $tender, $user, $tender->id);

        $left = $waiting->count() - $n - $dismissed;

        return back()->with('success', "{$n} confirmed, {$dismissed} dismissed".($left > 0 ? ", {$left} left for you to check." : '.'));
    }

    /**
     * @param  list<string>  $ids  suggestions still waiting
     * @return array<string, mixed>|null
     */
    private function triageProps(Tender $tender, array $ids): ?array
    {
        $t = $tender->ai_triage;
        if ($t === null) {
            return null;
        }

        return [
            'lots' => $t['lots'],
            'recommended' => $t['recommended'],
            'noFit' => $t['noFit'] ?? null,
            'items' => (object) array_intersect_key($t['items'], array_flip($ids)),
            'at' => $t['at'],
        ];
    }
}
