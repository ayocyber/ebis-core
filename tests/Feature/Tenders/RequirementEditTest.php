<?php

use App\Enums\TenantRole;
use App\Models\AuditEvent;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Emma Richardson']);
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    $this->editor = User::factory()->create(['name' => 'Sam Patel']);
    $this->tenant->addMember($this->editor, TenantRole::Editor);
    $this->editor->switchTenant($this->tenant);

    asTenantOf($this->tenant, function () {
        $this->tender = Tender::factory()->create();
        $this->doc = TenderDocument::create([
            'tender_id' => $this->tender->id, 'name' => 'ITT.pdf', 'kind' => 'pdf', 'role' => 'itt', 'size_bytes' => 1000,
            'disk' => 'local', 'path' => 'tenders/itt.pdf', 'sha256' => str_repeat('a', 64), 'extraction_status' => 'done',
        ]);
        // Read from the tender: a mandatory turnover rule.
        $this->req = Requirement::create([
            'tender_id' => $this->tender->id, 'code' => 'M-01', 'title' => 'Turnover £1m', 'text' => 'Turnover of at least £1,000,000.',
            'category' => 'mandatory', 'topic' => 'financial', 'check_rule' => ['type' => 'turnover_min', 'amount' => 1_000_000, 'years' => 2],
            'document_id' => $this->doc->id, 'page' => 4, 'section' => '4.1', 'quote' => '4.1 Turnover of at least £1,000,000 in each of the last two years.',
            'origin' => 'found', 'confirmed_at' => now(),
        ]);
    });
    $this->url = "/tenders/{$this->tender->id}/requirements/{$this->req->id}";
});

function asTenantOf(Tenant $tenant, callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs($tenant, $fn);
}

/** The edit form as sent, with the requirement's current values unless overridden. */
function editInput(Requirement $r, array $overrides = []): array
{
    return [
        'title' => $r->title, 'text' => $r->text, 'category' => $r->category->value, 'topic' => $r->topic->value,
        'check' => $r->check_rule ?? ['type' => 'judgement'],
        'document_id' => $r->document_id, 'page' => $r->page, 'section' => $r->section, 'quote' => $r->quote,
        'reason' => 'Corrected after reading the full pack.',
        ...$overrides,
    ];
}

it('needs a reason for every change, and shows who changed it and how it first read', function () {
    $this->actingAs($this->editor)->patch($this->url, editInput($this->req, ['title' => 'Minimum turnover', 'reason' => '']))
        ->assertSessionHasErrors('reason');

    $this->patch($this->url, editInput($this->req, ['title' => 'Minimum turnover']))->assertSessionHas('success', 'Requirement saved.');
    $req = $this->req->fresh();
    expect($req->title)->toBe('Minimum turnover')
        ->and($req->edit_reason)->toBe('Corrected after reading the full pack.')
        ->and($req->as_read)->toEqual(['title' => 'Turnover £1m', 'category' => 'mandatory', 'check_rule' => ['type' => 'turnover_min', 'amount' => 1_000_000, 'years' => 2]])
        ->and($req->toFrontend()['humanEdit']['by'])->toBe('Sam Patel')
        ->and($req->toFrontend()['humanEdit']['was']['title'])->toBe('Turnover £1m');

    // A second edit keeps how it first read.
    $this->patch($this->url, editInput($req, ['title' => 'Turnover over £1m', 'reason' => 'Clearer title for the team.']));
    expect($req->fresh()->as_read['title'])->toBe('Turnover £1m');
});

it('never changes the tender’s own words or where they are', function () {
    $this->actingAs($this->owner)->patch($this->url, editInput($this->req, [
        'quote' => 'Turnover of at least £10.', 'page' => 9, 'section' => '9.9', 'document_id' => null, 'title' => 'Turnover',
    ]));

    $req = $this->req->fresh();
    expect($req->title)->toBe('Turnover')
        ->and($req->quote)->toBe('4.1 Turnover of at least £1,000,000 in each of the last two years.')
        ->and($req->page)->toBe(4)
        ->and($req->section)->toBe('4.1')
        ->and($req->document_id)->toBe($this->doc->id)
        ->and($req->toFrontend()['sourceLocked'])->toBeTrue();
});

it('lets an editor make it stricter straight away', function () {
    $this->actingAs($this->editor)->patch($this->url, editInput($this->req, ['check' => ['type' => 'turnover_min', 'amount' => 1_500_000, 'years' => 3]]))
        ->assertSessionHas('success', 'Requirement saved.');

    expect($this->req->fresh()->check_rule)->toMatchArray(['amount' => 1_500_000, 'years' => 3])
        ->and($this->req->fresh()->pending_change)->toBeNull();
});

it('holds a change that makes it easier to pass until an owner approves it', function (array $change) {
    $this->actingAs($this->editor)->patch($this->url, editInput($this->req, $change))
        ->assertSessionHas('success', 'This makes the requirement easier to pass, so an owner needs to approve it first.');

    // Nothing changes until then.
    $req = $this->req->fresh();
    expect($req->category->value)->toBe('mandatory')
        ->and($req->check_rule['amount'])->toBe(1_000_000)
        ->and($req->pending_change['by'])->toBe('Sam Patel')
        ->and($req->toFrontend()['pending']['reason'])->toBe('Corrected after reading the full pack.');

    // Only an owner decides.
    $this->post("{$this->url}/approve")->assertForbidden();
    $this->actingAs($this->owner)->post("{$this->url}/approve")->assertSessionHas('success', 'Change approved.');

    $req = $this->req->fresh();
    expect($req->pending_change)->toBeNull()
        ->and($req->toFrontend()['humanEdit']['by'])->toBe('Sam Patel');
    $actions = asTenantOf($this->tenant, fn () => AuditEvent::orderBy('id')->pluck('action')->all());
    expect($actions)->toBe(['asked an owner to approve a change to', 'approved the change to', 'edited requirement']);
})->with([
    'lower type' => [['category' => 'informational']],
    'rule removed' => [['check' => ['type' => 'judgement']]],
    'lower amount' => [['check' => ['type' => 'turnover_min', 'amount' => 500_000, 'years' => 2]]],
    'other rule' => [['check' => ['type' => 'years_trading', 'years' => 1]]],
]);

it('lets an owner turn a change down, leaving the requirement as it was', function () {
    $this->actingAs($this->editor)->patch($this->url, editInput($this->req, ['category' => 'informational']));
    $this->actingAs($this->owner)->post("{$this->url}/reject")->assertSessionHas('success');

    $req = $this->req->fresh();
    expect($req->category->value)->toBe('mandatory')->and($req->pending_change)->toBeNull()->and($req->edited_at)->toBeNull();
    $this->post("{$this->url}/approve")->assertNotFound(); // nothing waiting any more
});

it('lets an owner weaken it directly, still with a reason and marked', function () {
    $this->actingAs($this->owner)->patch($this->url, editInput($this->req, ['category' => 'informational', 'reason' => 'Background on the council’s duty.']))
        ->assertSessionHas('success', 'Requirement saved.');

    $req = $this->req->fresh();
    expect($req->category->value)->toBe('informational')
        ->and($req->toFrontend()['humanEdit']['was']['category'])->toBe('mandatory');
});

it('holds removing a mandatory requirement for an owner, with a reason', function () {
    $this->actingAs($this->editor)->delete($this->url)->assertSessionHasErrors('reason');
    $this->delete($this->url, ['reason' => 'Duplicate of clause 4.2.'])->assertSessionHas('success');
    expect($this->req->fresh())->not->toBeNull()
        ->and($this->req->fresh()->pending_change['remove'])->toBeTrue();

    $this->actingAs($this->owner)->post("{$this->url}/approve");
    expect(asTenantOf($this->tenant, fn () => Requirement::find($this->req->id)))->toBeNull();
});
