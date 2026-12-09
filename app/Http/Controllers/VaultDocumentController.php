<?php

namespace App\Http\Controllers;

use App\Http\Requests\Vault\StoreVaultDocumentRequest;
use App\Models\CompanyProfile;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\VaultReader;
use App\Support\Vault\AiCheck;
use App\Support\Vault\DocumentReader;
use App\Support\Vault\VaultUploader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Evidence vault (PRF-02, PRF-03). The document list itself is a shared Inertia
 * prop (`vault`) because tender pages check it too.
 */
class VaultDocumentController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('vault/index');
    }

    public function store(StoreVaultDocumentRequest $request, VaultUploader $uploader): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $doc = $uploader->store($request->file('file'), $request->safe()->except('file'), $user);

        return back()->with('success', "{$doc->title} saved to the vault.".self::checkSummary($doc));
    }

    /**
     * Reads a file before it is saved, to fill in the upload form from its text.
     * Nothing is stored.
     */
    public function read(Request $request, DocumentReader $reader, VaultReader $ai): JsonResponse
    {
        Gate::authorize('edit-tenant-data');
        $request->validate([
            'file' => ['required', 'file', 'max:'.VaultDocument::MAX_KB, 'extensions:'.implode(',', VaultDocument::EXTENSIONS)],
        ]);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $path = (string) $file->getRealPath();
        $extension = strtolower($file->getClientOriginalExtension());

        // Job 3: Claude reads it (scans and photos too). The reading is kept for a day, so
        // saving the same file reuses it instead of paying again.
        if ($ai->enabled()) {
            $sha = (string) hash_file('sha256', $path);
            try {
                $reading = VaultUploader::cachedReading($sha)
                    ?? $ai->read($path, $extension, $file->getClientOriginalName(), CompanyProfile::first());
                VaultUploader::cacheReading($sha, $reading);

                $form = VaultReader::forForm($reading);
                // Another company's document: say so before it is saved.
                $form['other_company'] = AiCheck::otherCompany($form['company_name'], CompanyProfile::first()) ? $form['company_name'] : null;

                return response()->json($form);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return response()->json($reader->read($path, $extension));
    }

    /** Read the document again, e.g. after correcting its details or the company profile. */
    public function check(string $document, VaultUploader $uploader): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $doc = VaultDocument::findOrFail($document);
        $uploader->check($doc);

        return back()->with('success', "{$doc->title} checked.".self::checkSummary($doc->fresh() ?? $doc));
    }

    private static function checkSummary(VaultDocument $doc): string
    {
        $warnings = collect($doc->check_notes ?? [])->where('level', 'warn')->count();

        return match ($doc->check_status) {
            'passed' => ' Its content matches what you entered.',
            'unreadable' => ' Its text couldn’t be read, so check it yourself.',
            'warnings' => " {$warnings} thing".($warnings > 1 ? 's' : '').' to look at: open it in the vault.',
            default => '',
        };
    }

    // Ids, not route-model binding: binding runs before the `tenant` middleware sets
    // the company, so the lookup must happen here, inside the tenant scope (404 otherwise).

    public function download(string $document): StreamedResponse
    {
        $document = VaultDocument::findOrFail($document);
        abort_unless(Storage::disk($document->disk)->exists($document->path), 404, 'The file is missing from storage.');

        return Storage::disk($document->disk)->download($document->path, $document->file_name);
    }

    public function destroy(Request $request, string $document, VaultUploader $uploader): RedirectResponse
    {
        Gate::authorize('edit-tenant-data');
        $document = VaultDocument::findOrFail($document);
        /** @var User $user */
        $user = $request->user();
        $uploader->delete($document, $user);

        return back()->with('success', "{$document->title} deleted.");
    }
}
