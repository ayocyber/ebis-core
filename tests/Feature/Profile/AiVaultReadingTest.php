<?php

use App\Models\CompanyProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\VaultReader;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenders\TextExtractor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TenderFiles;

/** Answers like Claude reading a vault document, without calling the API. */
class FakeVaultClaude extends VaultReader
{
    public int $calls = 0;

    public ?array $answer = null;

    public ?Throwable $error = null;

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

        return [$this->answer, 3000, 600];
    }
}

/** Claude's reading of an employer's liability certificate, with changes. */
function vaultAnswer(array $overrides = []): array
{
    return array_replace_recursive([
        'readable' => true,
        'kind' => 'el',
        'company_name' => 'Bluewave Networks Limited',
        'company_number' => null,
        'issuer' => 'Aviva Insurance Ltd',
        'reference' => 'EL-4471',
        'issued_at' => '2026-03-13',
        'expires_at' => '2027-03-12',
        'details' => [
            'insurance_types' => [['type' => 'el', 'cover' => 10_000_000]],
            'standard' => null, 'scope' => null, 'year_end' => null, 'turnover' => null, 'profit' => null,
            'accountant' => null, 'client' => null, 'contract_value' => null, 'person' => null,
        ],
        'summary' => 'Employer’s liability cover of £10,000,000 with Aviva, valid until 12 March 2027.',
        'problems' => [],
        'confidence' => 93,
    ], $overrides);
}

function vaultCompany(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

function aiUpload(UploadedFile $file, array $details): VaultDocument
{
    test()->post('/vault/documents', ['file' => $file, 'category' => 'insurance', ...$details])->assertSessionHasNoErrors();

    return vaultCompany(fn () => VaultDocument::latest('created_at')->latest('id')->firstOrFail());
}

function aiWarnings(VaultDocument $doc): array
{
    return collect($doc->check_notes)->where('level', 'warn')->pluck('text')->all();
}

function elCertificate(): UploadedFile
{
    return TenderFiles::pdf('EL certificate.pdf', ['Certificate of Employer’s Liability Insurance. Policyholder: Bluewave Networks Limited.']);
}

beforeEach(function () {
    Storage::fake('local');
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    vaultCompany(fn () => CompanyProfile::factory()->create([
        'legal_name' => 'Bluewave Networks Ltd',
        'company_number' => '08412345',
        'insurance' => [['label' => 'Employer’s liability', 'cover' => 10_000_000]],
    ]));
    $this->claude = new FakeVaultClaude(app(TextExtractor::class));
    $this->claude->answer = vaultAnswer();
    app()->instance(VaultReader::class, $this->claude);
    $this->actingAs($this->owner);
});

it('fills in the upload form from what Claude reads, including the issue date', function () {
    $this->post('/vault/read', ['file' => elCertificate()])
        ->assertOk()
        ->assertJson([
            'readable' => true, 'kind' => 'el', 'issuer' => 'Aviva Insurance Ltd', 'reference' => 'EL-4471',
            'issued_at' => '2026-03-13', 'expires_at' => '2027-03-12', 'fact' => 'Cover: £10,000,000',
            'confidence' => 93, 'ai' => true,
        ]);
});

it('reads a file once: saving it after the form was filled does not pay again', function () {
    $file = elCertificate();
    $this->post('/vault/read', ['file' => $file])->assertOk();
    $doc = aiUpload($file, ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);

    expect($this->claude->calls)->toBe(1)
        ->and($doc->check_status)->toBe('passed')
        ->and($doc->ai_reading['summary'])->toContain('£10,000,000')
        ->and($doc->toFrontend()['check']['ai'])->toBe(['confidence' => 93]);

    // "Check again" compares again but doesn't read again.
    $this->post("/vault/documents/{$doc->id}/check")->assertSessionHas('success');
    expect($this->claude->calls)->toBe(1);
});

it('warns when the document is another company’s', function () {
    $this->claude->answer = vaultAnswer(['company_name' => 'Northgate Cabling Ltd']);
    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);

    expect(aiWarnings($doc))->toContain('This document is for Northgate Cabling Ltd, not Bluewave Networks Ltd. Is it another company’s document?');
});

it('warns when it has expired, or the expiry entered differs from the document', function () {
    $this->claude->answer = vaultAnswer(['expires_at' => '2026-01-31']);
    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-01-31']);

    expect(aiWarnings($doc))->toBe([
        'The document says it expires on 31 Jan 2026, but 31 Jan 2027 was entered. Check it.',
    ]);

    $this->claude->answer = vaultAnswer(['expires_at' => '2026-01-31', 'reference' => 'EL-2']);
    $doc = aiUpload(TenderFiles::pdf('old.pdf', ['Old certificate']), ['title' => 'Employer’s liability insurance']);
    expect(aiWarnings($doc))->toContain(
        'The document expires on 31 Jan 2026. Add the expiry date so you are reminded to renew it.',
        'It expired on 31 Jan 2026. Upload the renewed one.',
    );
});

it('says a certificate of incorporation does not expire', function () {
    $this->claude->answer = vaultAnswer(['kind' => 'incorp', 'expires_at' => null, 'company_number' => '08412345', 'details' => ['insurance_types' => []]]);
    $doc = aiUpload(TenderFiles::pdf('incorporation.pdf', ['Certificate of incorporation']), [
        'title' => 'Certificate of incorporation', 'category' => 'company', 'expires_at' => '2030-01-01',
    ]);

    expect(aiWarnings($doc))->toBe(['A certificate of incorporation doesn’t expire, but an expiry date was entered. Remove it.'])
        ->and(collect($doc->check_notes)->pluck('text'))->toContain('Your company number (08412345) is on it.');
});

it('flags the wrong kind of document, a different cover, and anything odd', function () {
    $this->claude->answer = vaultAnswer([
        'kind' => 'pl',
        'details' => ['insurance_types' => [['type' => 'pl', 'cover' => 5_000_000]]],
        'problems' => ['Page 2 of 2 seems to be missing.'],
    ]);
    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);

    expect(aiWarnings($doc))->toContain(
        'This looks like a public liability certificate, not an employer’s liability certificate. Is it the right file?',
        'Page 2 of 2 seems to be missing.',
    );

    // One certificate covering both: employer's liability is on it, so it is the right file, but the cover differs.
    $this->claude->answer = vaultAnswer([
        'kind' => 'pl', 'reference' => 'COMBINED',
        'details' => ['insurance_types' => [['type' => 'pl', 'cover' => 5_000_000], ['type' => 'el', 'cover' => 5_000_000]]],
    ]);
    $doc = aiUpload(TenderFiles::pdf('combined.pdf', ['Combined liability']), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);
    expect(aiWarnings($doc))->toBe(['The document shows cover of £5,000,000, but your profile says £10,000,000. Check which is right.']);
});

it('says when AI can’t read it, or is unsure', function () {
    $this->claude->answer = vaultAnswer(['readable' => false]);
    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance']);
    expect($doc->check_status)->toBe('unreadable');

    $this->claude->answer = vaultAnswer(['confidence' => 45, 'reference' => 'X']);
    $doc = aiUpload(TenderFiles::pdf('blurry.pdf', ['blurry']), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);
    expect(aiWarnings($doc))->toContain('ProcurPilot wasn’t sure how it read this document (45% sure). Check the details yourself.');
});

it('reads photos, but not ones over Claude’s 5 MB limit', function () {
    $photo = UploadedFile::fake()->image('el.jpg', 50, 50);
    $this->post('/vault/read', ['file' => $photo])->assertOk()->assertJson(['ai' => true, 'kind' => 'el']);

    $big = UploadedFile::fake()->createWithContent('big.jpg', str_repeat('x', 6 * 1024 * 1024));
    $this->post('/vault/read', ['file' => $big])->assertOk()->assertJsonMissing(['ai' => true]);
});

it('falls back to the checks without AI when Claude fails', function () {
    $this->claude->error = new RuntimeException('overloaded');
    $this->post('/vault/read', ['file' => elCertificate()])->assertOk()->assertJsonMissing(['ai' => true]);

    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance']);
    expect($doc->ai_reading)->toBeNull()
        ->and($doc->check_status)->not->toBeNull()
        ->and(collect($doc->check_notes)->pluck('text'))->toContain('Looks like an employer’s liability certificate.');
});

it('treats accounts as never expiring, and checks the issuer typed in', function () {
    $this->claude->answer = vaultAnswer([
        'kind' => 'accounts', 'expires_at' => null, 'issuer' => 'Hartley & Co Chartered Accountants',
        'details' => ['insurance_types' => [], 'turnover' => 2_400_000, 'year_end' => '2025-03-31'],
    ]);
    $doc = aiUpload(TenderFiles::pdf('accounts.pdf', ['Annual accounts']), [
        'title' => 'Latest accounts', 'category' => 'financial', 'issuer' => 'hello', 'expires_at' => '2027-01-01',
    ]);

    expect(aiWarnings($doc))->toBe([
        'A set of accounts doesn’t expire, but an expiry date was entered. Remove it.',
        'The document was issued by Hartley & Co Chartered Accountants, but “hello” was entered. Check it.',
    ])->and(collect($doc->check_notes)->pluck('text'))->toContain('Looks like a set of accounts.');
});

it('flags a file that is not what its title says, e.g. a slide deck uploaded as accounts', function () {
    $this->claude->answer = vaultAnswer(['kind' => 'other', 'company_name' => 'N-Gas Limited', 'expires_at' => null, 'details' => ['insurance_types' => []]]);
    $doc = aiUpload(TenderFiles::pdf('deck.pdf', ['GAVAS 3.0']), ['title' => 'Latest accounts', 'category' => 'financial']);

    expect(aiWarnings($doc))->toContain(
        'This looks like another kind of document, not a set of accounts. Is it the right file?',
        'This document is for N-Gas Limited, not Bluewave Networks Ltd. Is it another company’s document?',
    );
});

it('tells the screen plainly when it is the wrong file, and what it really is', function () {
    $this->claude->answer = vaultAnswer(['kind' => 'other', 'summary' => 'A four-slide product deck for GAVAS 3.0.', 'details' => ['insurance_types' => []]]);
    $doc = aiUpload(TenderFiles::pdf('deck.pdf', ['GAVAS 3.0']), ['title' => 'Latest accounts', 'category' => 'financial']);

    expect($doc->load(['facts', 'uploader'])->toFrontend()['check'])
        ->toMatchArray(['wrong' => true, 'foundInstead' => 'A four-slide product deck for GAVAS 3.0.']);
});

it('does not call a right file wrong', function () {
    $doc = aiUpload(elCertificate(), ['title' => 'Employer’s liability insurance', 'expires_at' => '2027-03-12']);

    expect($doc->load(['facts', 'uploader'])->toFrontend()['check'])->not->toHaveKey('wrong');
});

it('says what a file really is before it is saved, even when it is no evidence type at all', function () {
    $this->claude->answer = vaultAnswer(['kind' => 'other', 'company_name' => null, 'summary' => 'A plan for AI features in a software product.']);
    $this->post('/vault/read', ['file' => TenderFiles::pdf('ProcurPilot AI plan.pdf', ['AI plan'])])
        ->assertOk()
        ->assertJson(['kind' => null, 'read_as' => 'other', 'summary' => 'A plan for AI features in a software product.', 'other_company' => null]);
});

it('says before saving when the document is another company’s', function () {
    $this->claude->answer = vaultAnswer(['company_name' => 'Northgate Cabling Ltd']);
    $this->post('/vault/read', ['file' => elCertificate()])
        ->assertOk()
        ->assertJson(['read_as' => 'el', 'other_company' => 'Northgate Cabling Ltd']);
});
