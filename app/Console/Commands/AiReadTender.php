<?php

namespace App\Console\Commands;

use App\Enums\ExtractionStatus;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Support\Ai\TenderReader;
use App\Support\Requirements\RequirementBook;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Console\Command;

/**
 * Has Claude read a tender's documents again (docs/ai-plan.md, job 1), for documents
 * uploaded before AI reading existed. Each reading costs money, so it only runs on
 * the tender or document named.
 */
class AiReadTender extends Command
{
    protected $signature = 'tenders:ai-read
        {tender? : Tender id, reference or part of its title}
        {--document= : Only this document id}
        {--list : List tenders and their documents, without reading anything}';

    protected $description = 'Have Claude read a tender’s documents and suggest its requirements';

    public function handle(CurrentTenant $current, RequirementBook $book, TenderReader $reader): int
    {
        if (! $this->option('list') && ! $reader->enabled()) {
            $this->error('AI is off: set ANTHROPIC_API_KEY in .env.');

            return self::FAILURE;
        }

        $search = (string) $this->argument('tender');
        $documentId = $this->option('document');
        $total = 0.0;
        $matched = 0;

        Tenant::query()->each(function (Tenant $tenant) use ($current, $book, $search, $documentId, &$total, &$matched) {
            $current->runAs($tenant, function () use ($book, $search, $documentId, &$total, &$matched) {
                $tenders = Tender::query()
                    ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->whereKey($search)->orWhere('reference', $search)->orWhere('title', 'like', "%{$search}%")))
                    ->get();

                foreach ($tenders as $tender) {
                    $docs = TenderDocument::withoutText()->where('tender_id', $tender->id)
                        ->when($documentId, fn ($q) => $q->whereKey($documentId))
                        ->get();

                    if ($this->option('list') || $search === '') {
                        $this->line("<info>{$tender->id}</info>  {$tender->buyer_name} · {$tender->reference} · {$tender->title}");
                        foreach ($docs as $d) {
                            $this->line("    {$d->id}  {$d->name}  ({$d->pages} pages, {$d->extraction_status->value})");
                        }

                        continue;
                    }

                    foreach ($docs as $doc) {
                        if (! in_array($doc->extraction_status, [ExtractionStatus::Done, ExtractionStatus::Partial], true)) {
                            continue;
                        }
                        $matched++;
                        $this->line("Reading {$doc->name}…");
                        $added = $book->suggestFrom($doc);
                        $doc->refresh();
                        $ai = $doc->ai_reading ?? [];
                        if (isset($ai['error'])) {
                            $this->warn("  {$ai['error']} {$added} keyword suggestions.");

                            continue;
                        }
                        $total += (float) ($ai['cost_usd'] ?? 0);
                        $match = $ai['document']['matches_tender'] ?? 'unsure';
                        $this->info(sprintf('  %d requirements suggested · belongs to this tender: %s · cost $%.4f', $added, $match, $ai['cost_usd'] ?? 0));
                        if ($match === 'no') {
                            $this->warn('  Wrong tender? '.($ai['document']['mismatch_reason'] ?? ''));
                        }
                    }
                    $tender->refreshStage();
                }
            });
        });

        if (! $this->option('list') && $search !== '') {
            $this->line($matched === 0 ? 'No readable documents matched.' : sprintf('Total cost: $%.4f', $total));
        } elseif ($search === '' && ! $this->option('list')) {
            $this->line('Name a tender to read it, e.g. php artisan tenders:ai-read 113657-2026');
        }

        return self::SUCCESS;
    }
}
