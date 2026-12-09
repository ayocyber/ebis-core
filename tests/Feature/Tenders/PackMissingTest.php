<?php

use App\Models\CompanyProfile;
use App\Models\EligibilityRun;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\TenderDocument;
use App\Models\User;
use App\Support\Tenancy\CurrentTenant;

/** A tender picked from Find a Tender: only the public notice has been read. */
function packCompany(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

function addPackDoc(string $name): void
{
    packCompany(fn () => TenderDocument::create([
        'tender_id' => test()->tender->id, 'name' => $name, 'kind' => 'docx', 'role' => 'other', 'size_bytes' => 2000,
        'disk' => 'local', 'path' => "t/{$name}", 'sha256' => sha1($name), 'extraction_status' => 'done', 'uploaded_by' => test()->owner->id,
    ]));
}

function latestCheck(): EligibilityRun
{
    test()->post('/tenders/'.test()->tender->id.'/eligibility')->assertSessionHasNoErrors();

    return packCompany(fn () => EligibilityRun::latest('created_at')->latest('id')->firstOrFail());
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    packCompany(function () {
        CompanyProfile::factory()->create(['incorporated_at' => '2010-01-01']);
        $this->tender = Tender::factory()->create([
            'deadline' => now()->addWeeks(3)->setTime(12, 0), 'source_url' => 'https://www.find-tender.service.gov.uk/Notice/112568-2026',
        ]);
        // The person adds a requirement themselves, which the company meets.
        Requirement::create([
            'tender_id' => $this->tender->id, 'code' => 'M-01', 'title' => 'Trading 3 years', 'text' => 'Trading for 3 years',
            'category' => 'mandatory', 'topic' => 'financial', 'check_rule' => ['type' => 'years_trading', 'years' => 3],
            'origin' => 'manual', 'confirmed_at' => now(),
        ]);
    });
    addPackDoc('Tender notice - Find a Tender.docx');
    $this->actingAs($this->owner);
});

it('never says Qualifies, and caps the score, while only the notice has been read', function () {
    $run = latestCheck();

    expect($run->pack_missing)->toBeTrue()
        ->and($run->score)->toBe(50)
        ->and($run->verdict)->toBe('conditional');

    $this->get("/tenders/{$this->tender->id}/eligibility")->assertInertia(fn ($page) => $page
        ->where('run.packMissing', true)->where('run.packCap', 50)->where('run.score', 50));
});

it('asks to check again once the pack is added, then gives the full result', function () {
    latestCheck();
    addPackDoc('ITT pack.pdf');

    $this->get("/tenders/{$this->tender->id}/eligibility")->assertInertia(fn ($page) => $page->where('run.outdated', true));

    $run = latestCheck();
    expect($run->pack_missing)->toBeFalse()
        ->and($run->score)->toBe(100)
        ->and($run->verdict)->toBe('qualifies');
});

it('does not cap tenders uploaded by hand', function () {
    packCompany(fn () => $this->tender->forceFill(['source_url' => null])->save());

    expect(latestCheck())->pack_missing->toBeFalse()->score->toBe(100);
});
