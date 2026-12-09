<?php

use App\Enums\TenantRole;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\User;
use App\Support\Ai\RequirementTriage;
use App\Support\Tenancy\CurrentTenant;

/** Sorts like Claude, without calling the API. Answers are keyed by requirement title. */
class FakeTriage extends RequirementTriage
{
    /** @var array<string, array{lot?: string|null, dup?: string|null, req?: bool}> */
    public array $tags = [];

    public bool $on = true;

    public int $calls = 0;

    public ?string $noFit = null;

    public function enabled(): bool
    {
        return $this->on;
    }

    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        $this->calls++;
        preg_match_all('/<suggestion id="([^"]+)">\n([^(]+) \(/', (string) $content, $m, PREG_SET_ORDER);
        $ids = [];
        foreach ($m as [, $id, $title]) {
            $ids[trim($title)] = $id;
        }
        $items = [];
        foreach ($ids as $title => $id) {
            $t = $this->tags[$title] ?? [];
            $items[] = ['requirement_id' => $id, 'lot' => $t['lot'] ?? null, 'duplicate_of' => isset($t['dup']) ? $ids[$t['dup']] : null,
                'is_requirement' => $t['req'] ?? true, 'reason' => "Sorted {$title}."];
        }
        $items[] = ['requirement_id' => 'not-a-real-id', 'lot' => null, 'duplicate_of' => null, 'is_requirement' => true, 'reason' => 'x'];

        return [[
            'lots' => [['key' => '1', 'name' => 'General Repairs'], ['key' => '4', 'name' => 'Roofing Repairs'], ['key' => '', 'name' => 'blank']],
            'recommended_lots' => [['key' => '1', 'reason' => 'You do general repairs.'], ['key' => '99', 'reason' => 'Made up.']],
            'items' => $items,
            'no_fit' => $this->noFit,
        ], 4000, 1500];
    }
}

function triageAs(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

function suggestion(string $title, string $category = 'mandatory'): Requirement
{
    return Requirement::create([
        'tender_id' => test()->tender->id, 'title' => $title, 'text' => $title,
        'category' => $category, 'topic' => 'technical', 'origin' => 'ai',
    ]);
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    $this->ai = new FakeTriage;
    app()->instance(RequirementTriage::class, $this->ai);

    triageAs(function () {
        $this->tender = Tender::factory()->create(['deadline' => now()->addWeeks(4)]);
        suggestion('Cyber Essentials');
        suggestion('Roofing ability');
        suggestion('Referee for Lot 1');
        suggestion('Referee for Lot 1 again');
        suggestion('Community benefits menu is guidance');
        suggestion('Contract delivery', 'scored');
    });
    $this->ai->tags = [
        'Roofing ability' => ['lot' => '4'],
        'Referee for Lot 1' => ['lot' => '1'],
        'Referee for Lot 1 again' => ['lot' => '1', 'dup' => 'Referee for Lot 1'],
        'Community benefits menu is guidance' => ['req' => false],
    ];
    $this->actingAs($this->owner);
});

it('sorts the suggestions, keeps only real lots and ids, and confirms nothing', function () {
    $res = $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertOk();

    expect($res->json('triage.lots'))->toBe([['key' => '1', 'name' => 'General Repairs'], ['key' => '4', 'name' => 'Roofing Repairs']])
        ->and($res->json('triage.recommended'))->toBe([['key' => '1', 'reason' => 'You do general repairs.']])
        ->and($res->json('triage.items'))->toHaveCount(6)
        ->and(triageAs(fn () => Requirement::whereNotNull('confirmed_at')->count()))->toBe(0)
        ->and(triageAs(fn () => $this->tender->fresh()->ai_triage['cost_usd']))->toBeGreaterThan(0);

    // The page shows it after a reload.
    $this->get('/tenders/'.$this->tender->id.'/requirements')
        ->assertInertia(fn ($p) => $p->where('triage.lots.0.key', '1')->where('canTriage', true)->has('triage.items', 6));
});

it('applies the choice for the lots picked: other lots, repeats and guidance are dismissed', function () {
    $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertOk();
    $this->post('/tenders/'.$this->tender->id.'/requirements/apply-triage', ['lots' => ['1']])
        ->assertSessionHas('success', '3 confirmed, 3 dismissed.');

    expect(triageAs(fn () => Requirement::whereNotNull('confirmed_at')->orderBy('title')->pluck('title')->all()))
        ->toBe(['Contract delivery', 'Cyber Essentials', 'Referee for Lot 1'])
        ->and(triageAs(fn () => Requirement::suggested()->count()))->toBe(0)
        ->and(triageAs(fn () => $this->tender->fresh()->ai_triage['chosen']))->toBe(['1']);
});

it('keeps another lot’s requirements when that lot is ticked', function () {
    $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertOk();
    $this->post('/tenders/'.$this->tender->id.'/requirements/apply-triage', ['lots' => ['1', '4']])
        ->assertSessionHas('success', '4 confirmed, 2 dismissed.');

    expect(triageAs(fn () => Requirement::whereNotNull('confirmed_at')->pluck('title')->all()))->toContain('Roofing ability');
});

it('decides a repeat is dismissed only when what it repeats is kept', function () {
    $t = ['items' => [
        'a' => ['lot' => '4', 'duplicate_of' => null, 'is_requirement' => true, 'reason' => ''],
        'b' => ['lot' => null, 'duplicate_of' => 'a', 'is_requirement' => true, 'reason' => ''],
    ]];

    expect(RequirementTriage::decide($t, ['1'], ['a', 'b', 'c']))->toBe(['a' => 'dismiss', 'b' => 'confirm'])
        ->and(RequirementTriage::decide($t, ['4'], ['a', 'b']))->toBe(['a' => 'confirm', 'b' => 'dismiss']);
});

it('asks for the sort first, and says so when it is switched off or fails', function () {
    $this->post('/tenders/'.$this->tender->id.'/requirements/apply-triage', ['lots' => []])->assertSessionHas('error');

    $this->ai->on = false;
    $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertStatus(503);
    $this->get('/tenders/'.$this->tender->id.'/requirements')->assertInertia(fn ($p) => $p->where('canTriage', null));

    expect($this->ai->calls)->toBe(0);
});

it('leaves mandatory dismissals for an owner when a member applies it', function () {
    $member = User::factory()->create();
    $this->tenant->addMember($member, TenantRole::Editor);
    $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertOk();

    $this->actingAs($member)->post('/tenders/'.$this->tender->id.'/requirements/apply-triage', ['lots' => ['1']])
        ->assertSessionHas('success', '3 confirmed, 0 dismissed, 3 left for you to check.');
});

it('ticks no lot when nothing fits, and says why', function () {
    $this->ai->noFit = 'This tender is for SEND therapists; your evidence is facilities management.';
    $res = $this->postJson('/tenders/'.$this->tender->id.'/requirements/triage')->assertOk();

    expect($res->json('triage.recommended'))->toBe([])
        ->and($res->json('triage.noFit'))->toBe('This tender is for SEND therapists; your evidence is facilities management.');
});
