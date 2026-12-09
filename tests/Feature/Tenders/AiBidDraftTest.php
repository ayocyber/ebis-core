<?php

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\BidSection;
use App\Models\CompanyProfile;
use App\Models\Gap;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\BidDrafter;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Testing\TestResponse;

/** Drafts like Claude, without calling the API. */
class FakeDrafter extends BidDrafter
{
    /** @var list<string> what Claude was sent */
    public array $sent = [];

    public array $answer = [];

    public ?Throwable $error = null;

    public bool $on = true;

    public function enabled(): bool
    {
        return $this->on;
    }

    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        $this->sent[] = (string) $content;

        return [[
            'body' => 'We deliver phased go-lives [Case study — Kent GP Federation].',
            'cited_document_ids' => [], 'missing' => [], 'commitments' => [], ...$this->answer,
        ], 9000, 2000];
    }
}

function draftCompany(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

function planSection(): BidSection
{
    return draftCompany(fn () => BidSection::where('title', 'Implementation plan')->sole());
}

function draftPlan(): TestResponse
{
    return test()->postJson('/tenders/'.test()->tender->id.'/sections/'.planSection()->id.'/draft');
}

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Emma Richardson']);
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    $this->drafter = new FakeDrafter;
    app()->instance(BidDrafter::class, $this->drafter);

    draftCompany(function () {
        CompanyProfile::factory()->create();
        $this->caseStudy = VaultDocument::factory()->create([
            'title' => 'Case study — Kent GP Federation', 'category' => 'experience',
            'ai_reading' => ['summary' => 'Rolled out to 40 practices in three phases.'],
        ]);
        $this->tender = Tender::factory()->create(['deadline' => now()->addWeeks(6)->setTime(12, 0)]);
        Requirement::create([
            'tender_id' => $this->tender->id, 'code' => 'S-01', 'title' => 'Implementation plan', 'text' => 'Set out your implementation plan',
            'quote' => 'Describe how you will implement the service in the first 90 days.', 'category' => 'scored', 'topic' => 'technical',
            'weight' => 30, 'origin' => 'ai', 'confirmed_at' => now(),
        ]);
    });
    $this->actingAs($this->owner)->post("/tenders/{$this->tender->id}/eligibility");
    $gaps = draftCompany(fn () => Gap::pluck('id')->all());
    $this->post("/tenders/{$this->tender->id}/decision", ['outcome' => 'proceed', 'acknowledged_blockers' => $gaps]);
});

it('drafts a section from the buyer’s words and the evidence, and keeps what was there', function () {
    $section = planSection();
    $section->forceFill(['body' => 'Our own opening line.', 'word_limit' => 500])->save();
    $this->drafter->answer = ['cited_document_ids' => [$this->caseStudy->id, 'made-up']];

    $res = draftPlan()->assertOk();

    expect($this->drafter->sent[0])
        ->toContain('Describe how you will implement the service in the first 90 days.')
        ->toContain('Rolled out to 40 practices in three phases.')
        ->toContain('Our own opening line.')
        ->toContain('word_limit="500"')
        ->toContain('buyer: '.$this->tender->buyer_name);
    $section->refresh();
    expect($section->body)->toBe('We deliver phased go-lives [Case study — Kent GP Federation].')
        ->and($section->status)->toBe('drafting')
        ->and($section->versions()->pluck('label')->all())->toBe(['Drafted by ProcurPilot', 'Before ProcurPilot draft'])
        ->and($section->versions()->where('label', 'Before ProcurPilot draft')->value('body'))->toBe('Our own opening line.')
        ->and($section->toFrontend()['warnings'])->toBe([])
        ->and($res->json('section.body'))->toBe($section->body)
        ->and(draftCompany(fn () => AuditEvent::where('action', 'drafted with AI a section of')->exists()))->toBeTrue();
});

it('flags made-up citations, missing evidence and promises in the Checks panel', function () {
    $this->drafter->answer = [
        'body' => 'We hold ISO 27001 [ISO 27001 certificate]. Pharmacy data: [TO ADD: how you import pharmacy results]. We will pay the Real Living Wage.',
        'missing' => ['No evidence for importing pharmacy results. Add a case study, or this answer will score low.'],
        'commitments' => ['Pay the Real Living Wage'],
    ];
    draftPlan()->assertOk();

    $warnings = collect(planSection()->toFrontend()['warnings']);
    expect($warnings->pluck('id')->all())->toBe(['ai-cite-0', 'ai-missing-0', 'ai-promise-0'])
        ->and($warnings->firstWhere('id', 'ai-cite-0'))->toMatchArray(['excerpt' => '[ISO 27001 certificate]', 'severity' => 'error']);

    // Once the person fixes the text, those flags go; the promise stays to confirm.
    $section = planSection();
    $section->forceFill(['body' => 'Pharmacy results come in nightly. We will pay the Real Living Wage.'])->save();
    expect(collect($section->toFrontend()['warnings'])->pluck('id')->all())->toBe(['ai-promise-0']);
});

it('reminds the person to declare AI use when the tender asks', function () {
    draftCompany(fn () => Requirement::create([
        'tender_id' => $this->tender->id, 'code' => 'M-09', 'title' => 'Declare use of AI',
        'text' => 'Bidders are required to declare their use of AI in preparing their response.', 'category' => 'mandatory',
        'topic' => 'submission', 'origin' => 'ai', 'confirmed_at' => now(),
    ]));
    draftPlan()->assertOk();

    expect(collect(planSection()->toFrontend()['warnings'])->firstWhere('id', 'ai-declare')['excerpt'])
        ->toBe('Bidders are required to declare their use of AI in preparing their response.');
});

it('does not remind about AI when the tender says nothing about it', function () {
    expect(BidDrafter::declareAiRule($this->tender))->toBeNull();
});

it('warns when the draft runs over the word limit', function () {
    planSection()->forceFill(['word_limit' => 5])->save();
    draftPlan()->assertOk();

    expect(collect(planSection()->toFrontend()['warnings'])->firstWhere('id', 'ai-words'))
        ->toMatchArray(['excerpt' => '10 words', 'severity' => 'warning']);
});

it('keeps the text and explains when AI fails, and hides the button when AI is off', function () {
    planSection()->forceFill(['body' => 'Keep me.'])->save();
    $this->drafter->error = new RuntimeException('overloaded');

    draftPlan()->assertStatus(502)->assertJsonPath('message', 'ProcurPilot couldn’t draft it just now. Try again in a minute, or write it yourself.');
    expect(planSection()->body)->toBe('Keep me.');

    $this->get("/tenders/{$this->tender->id}/bid")->assertInertia(fn ($page) => $page->where('aiDrafting', true));
    $this->drafter->on = false;
    $this->get("/tenders/{$this->tender->id}/bid")->assertInertia(fn ($page) => $page->missing('aiDrafting'));
    draftPlan()->assertStatus(503);
});

it('lets only people who can edit draft with AI', function () {
    $viewer = User::factory()->create();
    $this->tenant->members()->attach($viewer, ['role' => TenantRole::Viewer]);

    $this->actingAs($viewer);
    draftPlan()->assertForbidden();
    expect($this->drafter->sent)->toBe([]);
});

it('finds the AI declaration even in a suggestion nobody has confirmed yet', function () {
    draftCompany(fn () => Requirement::create([
        'tender_id' => $this->tender->id, 'code' => 'M-10', 'title' => 'Use of AI',
        'text' => 'Bidders are required to declare their use of AI in their response.', 'category' => 'mandatory',
        'topic' => 'submission', 'origin' => 'ai',
    ]));

    expect(BidDrafter::declareAiRule($this->tender))->toBe('Bidders are required to declare their use of AI in their response.');
});

it('names the lots chosen with Help me choose', function () {
    $section = planSection();
    $this->tender->forceFill(['ai_triage' => ['lots' => [['key' => '1', 'name' => 'General Repairs']], 'recommended' => [], 'items' => [], 'cost_usd' => 0, 'at' => now()->toIso8601ZuluString(), 'chosen' => ['1']]])->save();

    draftPlan()->assertOk();

    expect($this->drafter->sent[0])->toContain('<bidding_for>Lot 1 (General Repairs)</bidding_for>');
});

it('passes the team’s ideas to ProcurPilot, and accepts [Team notes] as a citation', function () {
    $section = planSection();
    $this->drafter->answer = ['body' => 'We run a 24/7 call centre [Team notes].'];

    $this->postJson('/tenders/'.$this->tender->id.'/sections/'.$section->id.'/draft', ['notes' => 'We run a 24/7 call centre.'])->assertOk();

    expect($this->drafter->sent[0])->toContain("<team_notes>\nWe run a 24/7 call centre.\n</team_notes>")
        ->and($section->fresh()->ai_draft['unknownCitations'])->toBe([]);

    draftPlan()->assertOk();
    expect($this->drafter->sent[1])->not->toContain('<team_notes>');
});
