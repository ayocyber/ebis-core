<?php

use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Models\User;
use App\Support\Ai\TenderReader;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TenderFiles;

/** A reader that answers like Claude without calling the API. */
function fakeClaude(?array $answer, ?Throwable $error = null): TenderReader
{
    return new class($answer, $error) extends TenderReader
    {
        public int $calls = 0;

        public function __construct(private ?array $answer, private ?Throwable $error) {}

        public function enabled(): bool
        {
            return true;
        }

        protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
        {
            $this->calls++;
            if ($this->error !== null) {
                throw $this->error;
            }

            return [$this->answer, 24000, 7000];
        }
    };
}

function claudeRequirement(array $overrides = []): array
{
    return [
        'title' => 'Minimum turnover of £900,000',
        'statement' => 'The bidder must have turnover of at least £900,000 in each of the last two years.',
        'quote' => '4.1 Minimum annual turnover of GBP 900,000 in each of the last two financial years.',
        'page' => 1,
        'section' => '4.1',
        'category' => 'mandatory',
        'topic' => 'financial',
        'weight' => null,
        'check' => ['type' => 'turnover_min', 'amount' => 900000, 'years' => 2, 'kind' => null, 'name' => null, 'count' => null],
        'confidence' => 92,
        'reason' => 'A pass/fail selection criterion for the bidder.',
        ...$overrides,
    ];
}

function claudeAnswer(array $requirements, string $matches = 'yes'): array
{
    return [
        'document' => [
            'buyer' => $matches === 'no' ? 'Stockport Council' : 'Eastbrook City Council',
            'reference' => $matches === 'no' ? '021635' : null,
            'title' => null,
            'matches_tender' => $matches,
            'mismatch_reason' => $matches === 'no' ? 'This document is for Stockport Council, ref 021635.' : null,
        ],
        'requirements' => $requirements,
        'scoring' => [['criterion' => 'Quality', 'weight' => 70, 'page' => 2], ['criterion' => 'Price', 'weight' => 30, 'page' => 2]],
        'submission_rules' => [['rule' => 'Submit through the council portal only.', 'page' => 1]],
    ];
}

function uploadAiTender(): void
{
    test()->actingAs(test()->owner)->post('/tenders', [
        'files' => [TenderFiles::pdf('ITT.pdf', [
            '1. Tenders must be submitted through the council portal.',
            '4. Selection criteria 4.1 Minimum annual turnover of GBP 900,000 in each of the last two financial years.',
        ])],
        'title' => 'Library Wi-Fi',
        'buyer_name' => 'Eastbrook City Council',
        'buyer_type' => 'local',
        'deadline' => now()->addWeeks(3)->toDateTimeString(),
    ]);
}

function inAiCompany(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
});

it('suggests the requirements Claude reads, marked with how sure it is', function () {
    app()->instance(TenderReader::class, fakeClaude(claudeAnswer([claudeRequirement()])));
    uploadAiTender();

    $s = inAiCompany(fn () => Requirement::suggested()->get());
    expect($s)->toHaveCount(1)
        ->and($s[0]->origin)->toBe('ai')
        ->and($s[0]->ai_confidence)->toBe(92)
        ->and($s[0]->check_rule)->toBe(['type' => 'turnover_min', 'amount' => 900000, 'years' => 2])
        // The quote is on page 2 of the file, whatever page Claude said.
        ->and($s[0]->page)->toBe(2)
        ->and($s[0]->sourceLocked())->toBeTrue()
        ->and($s[0]->toFrontend()['ai'])->toBe(['confidence' => 92, 'reason' => 'A pass/fail selection criterion for the bidder.']);

    $doc = inAiCompany(fn () => TenderDocument::sole());
    expect($doc->aiForFrontend())
        ->toMatchArray(['mismatch' => null, 'costUsd' => 0.236])
        ->and($doc->aiForFrontend()['scoring'][0])->toBe(['criterion' => 'Quality', 'weight' => 70, 'page' => 2]);
});

it('flags a quote that is not in the document, so a person checks it', function () {
    app()->instance(TenderReader::class, fakeClaude(claudeAnswer([claudeRequirement(['quote' => 'Bidders must hold ISO 9001.', 'confidence' => 95])])));
    uploadAiTender();

    $r = inAiCompany(fn () => Requirement::suggested()->sole());
    expect($r->ai_confidence)->toBe(40)
        ->and($r->ai_reason)->toContain('not found exactly in the document');
});

it('warns when the document belongs to another tender', function () {
    app()->instance(TenderReader::class, fakeClaude(claudeAnswer([], matches: 'no')));
    uploadAiTender();

    $doc = inAiCompany(fn () => TenderDocument::sole());
    expect($doc->aiForFrontend()['mismatch'])->toBe([
        'buyer' => 'Stockport Council',
        'reference' => '021635',
        'reason' => 'This document is for Stockport Council, ref 021635.',
    ]);
});

it('falls back to the keyword rules when Claude fails', function () {
    app()->instance(TenderReader::class, fakeClaude(null, new RuntimeException('overloaded')));
    uploadAiTender();

    $s = inAiCompany(fn () => Requirement::suggested()->get());
    expect($s)->not->toBeEmpty()
        ->and($s->every(fn ($r) => $r->origin === 'found'))->toBeTrue()
        ->and(inAiCompany(fn () => TenderDocument::sole())->aiForFrontend())->toBe(['error' => 'ProcurPilot could not read it; the keyword rules read it instead.']);
});

it('does not call Claude when AI is off', function () {
    $reader = fakeClaude(claudeAnswer([claudeRequirement()]));
    config(['services.anthropic.enabled' => false]);
    app()->instance(TenderReader::class, new class extends TenderReader
    {
        protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
        {
            throw new LogicException('Claude was called while AI is off.');
        }
    });
    uploadAiTender();

    expect(inAiCompany(fn () => Requirement::suggested()->get())->every(fn ($r) => $r->origin === 'found'))->toBeTrue()
        ->and($reader->calls)->toBe(0);
});

it('shows the AI findings on the requirements page', function () {
    app()->instance(TenderReader::class, fakeClaude(claudeAnswer([claudeRequirement()], matches: 'no')));
    uploadAiTender();
    $tender = inAiCompany(fn () => Tender::sole());

    $this->get("/tenders/{$tender->id}/requirements")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('suggestions.0.ai.confidence', 92)
            ->where('tender.documents.0.ai.mismatch.reference', '021635')
            ->where('tender.documents.0.ai.scoring.0.weight', 70));
});
