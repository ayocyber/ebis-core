<?php

use App\Enums\TenantRole;
use App\Models\CompanyProfile;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\User;
use App\Support\Ai\TenderFit;
use App\Support\Tenancy\CurrentTenant;

/** Judges like Claude, without calling the API. */
class FakeFit extends TenderFit
{
    public bool $on = true;

    /** @var list<string> */
    public array $sent = [];

    /** @var array<string, mixed> */
    public array $answer = ['verdict' => 'poor', 'reason' => 'This tender is for SEND therapists; you are an IT company.', 'lots' => ['2'], 'gaps' => ['HCPC-registered therapists']];

    public function enabled(): bool
    {
        return $this->on;
    }

    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        $this->sent[] = (string) $content;

        return [$this->answer, 3000, 300];
    }
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    $this->ai = new FakeFit;
    app()->instance(TenderFit::class, $this->ai);
    app(CurrentTenant::class)->runAs($this->tenant, function () {
        CompanyProfile::factory()->create(['sector' => 'IT services']);
        $this->tender = Tender::factory()->create(['title' => 'SEND therapies framework', 'deadline' => now()->addWeeks(2)]);
        Requirement::create(['tender_id' => $this->tender->id, 'title' => 'HCPC registration', 'text' => 'HCPC registration', 'category' => 'mandatory', 'topic' => 'certification', 'origin' => 'ai']);
    });
    $this->actingAs($this->owner);
});

it('checks the tender against the company and shows the verdict on the tender page', function () {
    $res = $this->postJson("/tenders/{$this->tender->id}/fit")->assertOk();

    expect($res->json('fit.verdict'))->toBe('poor')
        ->and($res->json('fit.gaps'))->toBe(['HCPC-registered therapists'])
        ->and($this->ai->sent[0])->toContain('SEND therapies framework')->toContain('IT services')->toContain('- HCPC registration');

    $this->get("/tenders/{$this->tender->id}")
        ->assertInertia(fn ($p) => $p->where('fit.verdict', 'poor')->where('fit.reason', 'This tender is for SEND therapists; you are an IT company.')->where('canCheckFit', true));
});

it('drops the gaps for a good fit, and keeps an unknown verdict cautious', function () {
    $this->ai->answer = ['verdict' => 'good', 'reason' => 'Your line of work.', 'lots' => [], 'gaps' => ['Something']];
    expect($this->postJson("/tenders/{$this->tender->id}/fit")->json('fit.gaps'))->toBe([]);

    $this->ai->answer = ['verdict' => 'great', 'reason' => 'x', 'lots' => [], 'gaps' => []];
    expect($this->postJson("/tenders/{$this->tender->id}/fit")->json('fit.verdict'))->toBe('possible');
});

it('is off without AI, and viewers can’t run it', function () {
    $viewer = User::factory()->create();
    $this->tenant->addMember($viewer, TenantRole::Viewer);
    $this->actingAs($viewer)->postJson("/tenders/{$this->tender->id}/fit")->assertForbidden();

    $this->ai->on = false;
    $this->actingAs($this->owner)->postJson("/tenders/{$this->tender->id}/fit")->assertStatus(503);
    $this->get("/tenders/{$this->tender->id}")->assertInertia(fn ($p) => $p->where('fit', null)->where('canCheckFit', null));
    expect($this->ai->sent)->toBe([]);
});
