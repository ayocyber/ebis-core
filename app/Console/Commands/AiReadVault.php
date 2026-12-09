<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\VaultDocument;
use App\Support\Ai\VaultReader;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Vault\VaultUploader;
use Illuminate\Console\Command;

/**
 * Has Claude read vault documents uploaded before AI reading existed (docs/ai-plan.md,
 * job 3). Each reading costs money, so it only runs on the document named, or on
 * every unread document when --all is given.
 */
class AiReadVault extends Command
{
    protected $signature = 'vault:ai-read
        {document? : Vault document id}
        {--all : Read every current document that AI hasn’t read yet}
        {--list : List documents without reading anything}';

    protected $description = 'Have Claude read evidence vault documents and check them';

    public function handle(CurrentTenant $current, VaultUploader $uploader, VaultReader $reader): int
    {
        $id = $this->argument('document');
        $listing = $this->option('list') || ($id === null && ! $this->option('all'));
        if (! $listing && ! $reader->enabled()) {
            $this->error('AI is off: set ANTHROPIC_API_KEY in .env.');

            return self::FAILURE;
        }

        $total = 0.0;
        Tenant::query()->each(function (Tenant $tenant) use ($current, $uploader, $id, $listing, &$total) {
            $current->runAs($tenant, function () use ($uploader, $id, $listing, &$total) {
                $docs = VaultDocument::current()
                    ->when($id, fn ($q) => $q->whereKey($id))
                    ->when(! $id && ! $listing, fn ($q) => $q->whereNull('ai_reading'))
                    ->get();

                foreach ($docs as $doc) {
                    if ($listing) {
                        $this->line(sprintf('%s  %-40s %s%s', $doc->id, $doc->title, $doc->file_name, $doc->ai_reading ? '  (read by AI)' : ''));

                        continue;
                    }
                    $this->line("Reading {$doc->title} ({$doc->file_name})…");
                    // Read again from scratch.
                    $doc->forceFill(['ai_reading' => null])->save();
                    $uploader->check($doc);
                    $doc->refresh();
                    if ($doc->ai_reading === null) {
                        $this->warn('  AI could not read it; checked without AI.');

                        continue;
                    }
                    $total += (float) ($doc->ai_reading['cost_usd'] ?? 0);
                    $this->info(sprintf('  %s · %d%% sure · $%.4f', $doc->ai_reading['kind'] ?? '?', $doc->ai_reading['confidence'] ?? 0, $doc->ai_reading['cost_usd'] ?? 0));
                    $this->line('  '.($doc->ai_reading['summary'] ?? ''));
                    foreach ($doc->check_notes ?? [] as $n) {
                        $this->line('  '.($n['level'] === 'ok' ? '✓' : '!').' '.$n['text']);
                    }
                }
            });
        });

        if (! $listing) {
            $this->line(sprintf('Total cost: $%.4f', $total));
        }

        return self::SUCCESS;
    }
}
