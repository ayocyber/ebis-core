<?php

use App\Enums\TenderStage;
use App\Models\BidSection;
use App\Models\CompanyProfile;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\TenderDecision;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['filesystems.vault_disk' => 'local']);
    $this->owner = User::factory()->create(['email' => 'demo@example.com']);
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    app(CurrentTenant::class)->runAs($this->tenant, fn () => CompanyProfile::factory()->create(['legal_name' => 'Acne Facility Ltd', 'sector' => 'Facilities management']));
});

it('loads evidence and five tenders, each at a different stage, and can run again safely', function () {
    $this->artisan('demo:stages', ['email' => 'demo@example.com'])->assertSuccessful();

    app(CurrentTenant::class)->runAs($this->tenant, function () {
        expect(VaultDocument::count())->toBe(11)
            ->and(VaultDocument::where('title', 'CHAS SSIP accreditation')->exists())->toBeTrue()
            ->and(Tender::pluck('stage', 'reference')->map(fn ($s) => $s->value)->all())->toEqual([
                'WCC/FM/2027/031' => TenderStage::Validation->value,
                'NBC/FM/2027/014' => TenderStage::Drafting->value,
                'KNT/FM/2027/009' => TenderStage::Compliance->value,
                'AAT/FM/2027/004' => TenderStage::Eligibility->value,
                'RDC/FM/2027/022' => TenderStage::Requirements->value,
            ])
            ->and(TenderDecision::count())->toBe(3);

        $drafting = Tender::where('reference', 'NBC/FM/2027/014')->first();
        expect(BidSection::where('tender_id', $drafting->id)->whereNotNull('body')->count())->toBeGreaterThan(0);
    });

    $this->artisan('demo:stages', ['email' => 'demo@example.com'])->assertSuccessful();
    app(CurrentTenant::class)->runAs($this->tenant, fn () => expect(Tender::count())->toBe(5)->and(VaultDocument::count())->toBe(11));
});

it('picks IT tenders for an IT company, and fails clearly for an unknown person', function () {
    app(CurrentTenant::class)->runAs($this->tenant, fn () => CompanyProfile::first()->update(['sector' => 'IT services']));
    $this->artisan('demo:stages', ['email' => 'demo@example.com'])->assertSuccessful();
    app(CurrentTenant::class)->runAs($this->tenant, fn () => expect(VaultDocument::where('title', 'Cyber Essentials Plus')->exists())->toBeTrue()
        ->and(Tender::where('reference', 'RDC/ICT/2027/022')->exists())->toBeTrue());

    $this->artisan('demo:stages', ['email' => 'nobody@example.com'])->assertFailed();
});
