<?php

use App\Enums\AssessmentStatus;
use App\Models\Assessment;
use App\Models\CompanyProfile;
use App\Models\EligibilityRun;
use App\Models\Gap;
use App\Models\Requirement;
use App\Models\Tenant;
use App\Models\Tender;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\EligibilityJudge;
use App\Support\Ai\ProofChecker;
use App\Support\Tenancy\CurrentTenant;

/** Judges like Claude, without calling the API. Answers are keyed by requirement title. */
class FakeJudge extends EligibilityJudge
{
    /** @var list<list<string>> titles asked about, per call */
    public array $asked = [];

    /** @var array<string, array<string, mixed>> */
    public array $answers = [];

    public ?Throwable $error = null;

    public function enabled(): bool
    {
        return true;
    }

    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        if ($this->error !== null) {
            throw $this->error;
        }
        preg_match_all('/<requirement id="([^"]+)">\n[A-Z]-\d+ · ([^(]+) \(/', (string) $content, $m, PREG_SET_ORDER);
        $this->asked[] = array_map(fn ($x) => trim($x[2]), $m);

        $judgements = [];
        foreach ($m as [, $id, $title]) {
            $judgements[] = [
                'requirement_id' => $id, 'status' => 'not_met', 'commitment' => false, 'proof_document_id' => null,
                'proof' => null, 'reason' => 'Nothing in the vault shows this.', 'fix' => 'Upload a case study.', 'confidence' => 80,
                ...($this->answers[trim($title)] ?? []),
            ];
        }

        return [['judgements' => $judgements], 5000, 1500];
    }
}

function judgeCompany(callable $fn): mixed
{
    return app(CurrentTenant::class)->runAs(test()->tenant, $fn);
}

function judgeRequirement(string $title, ?array $rule = null): Requirement
{
    static $n = 0;

    return Requirement::create([
        'tender_id' => test()->tender->id, 'code' => sprintf('M-%02d', ++$n), 'title' => $title, 'text' => $title,
        'category' => 'mandatory', 'topic' => 'experience', 'check_rule' => $rule, 'origin' => 'ai', 'confirmed_at' => now(),
    ]);
}

/** @return array<string, Assessment> */
function runJudged(): array
{
    test()->post('/tenders/'.test()->tender->id.'/eligibility')->assertSessionHasNoErrors();

    return judgeCompany(fn () => EligibilityRun::latest('created_at')->latest('id')->firstOrFail()
        ->assessments()->with('requirement')->get()->keyBy(fn ($a) => $a->requirement->title)->all());
}

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->tenant = Tenant::factory()->ownedBy($this->owner)->create();
    $this->judge = new FakeJudge;
    app()->instance(EligibilityJudge::class, $this->judge);

    judgeCompany(function () {
        CompanyProfile::factory()->create(['insurance' => [['label' => 'Public liability', 'cover' => 5_000_000]]]);
        VaultDocument::factory()->create(['title' => 'Public liability insurance', 'category' => 'insurance']);
        $this->caseStudy = VaultDocument::factory()->create([
            'title' => 'Case study — Kent GP Federation', 'category' => 'experience',
            'ai_reading' => ['summary' => 'Platform integrates with EMIS Web through IM1 across 40 practices.'],
        ]);
        $this->policy = VaultDocument::factory()->create([
            'title' => 'Safeguarding policy', 'category' => 'policy', 'expires_at' => now()->addWeek()->toDateString(),
        ]);
        $this->tender = Tender::factory()->create(['deadline' => now()->addWeeks(4)->setTime(12, 0)]);
        judgeRequirement('Public liability 5m', ['type' => 'insurance_min', 'kind' => 'public', 'amount' => 5_000_000]);
        judgeRequirement('EMIS integration experience');
        judgeRequirement('Pay the Real Living Wage');
        judgeRequirement('Safeguarding approach');
    });
    $this->actingAs($this->owner);
});

it('sends only the requirements no rule can check, and marks what Claude decided', function () {
    $this->judge->answers['EMIS integration experience'] = [
        'status' => 'met', 'proof_document_id' => $this->caseStudy->id, 'confidence' => 88,
        'proof' => 'Integrates with EMIS Web through IM1 across 40 practices.',
        'reason' => 'The Kent GP Federation case study shows EMIS Web integration.', 'fix' => null,
    ];
    $r = runJudged();

    expect($this->judge->asked)->toBe([['EMIS integration experience', 'Pay the Real Living Wage', 'Safeguarding approach']])
        ->and($r['Public liability 5m']->method)->toBe('rule');

    $emis = $r['EMIS integration experience'];
    expect($emis->status)->toBe(AssessmentStatus::Met)
        ->and($emis->method)->toBe('ai')
        ->and($emis->confidence)->toBe(88)
        ->and($emis->reviewed)->toBeFalse()
        ->and($emis->summary)->toBe('Proved by “Case study — Kent GP Federation”')
        ->and($emis->facts[0]['value'])->toBe('Integrates with EMIS Web through IM1 across 40 practices.')
        ->and($emis->load('requirement.document')->toFrontend())->toMatchArray(['confidence' => 0.88, 'assessedBy' => 'ProcurPilot'])
        ->and(judgeCompany(fn () => EligibilityRun::latest('created_at')->first())->ai_cost_usd)->toEqual(0.05);
});

it('never says Met without a real vault document as proof', function () {
    $this->judge->answers['EMIS integration experience'] = ['status' => 'met', 'proof_document_id' => 'made-up-id', 'confidence' => 95];
    $r = runJudged();

    expect($r['EMIS integration experience']->status)->toBe(AssessmentStatus::Unknown)
        ->and($r['EMIS integration experience']->summary)->toBe('ProcurPilot found no document to prove it');
});

it('leaves promises for the company to make, and opens gaps with Claude’s fix', function () {
    $this->judge->answers['Pay the Real Living Wage'] = ['status' => 'unknown', 'commitment' => true, 'reason' => 'This is a commitment you make when bidding.', 'fix' => null];
    $r = runJudged();

    expect($r['Pay the Real Living Wage']->status)->toBe(AssessmentStatus::Unknown)
        ->and($r['Pay the Real Living Wage']->summary)->toBe('A promise for you to make')
        ->and($r['Safeguarding approach']->status)->toBe(AssessmentStatus::NotMet);

    $gap = judgeCompany(fn () => Gap::where('requirement_id', $r['Safeguarding approach']->requirement_id)->sole());
    expect($gap->remedy)->toBe('Upload a case study.');
});

it('counts proof that expires before the deadline as only partly met', function () {
    $this->judge->answers['Safeguarding approach'] = ['status' => 'met', 'proof_document_id' => $this->policy->id, 'reason' => 'The policy covers it.', 'fix' => null];
    $r = runJudged();

    expect($r['Safeguarding approach']->status)->toBe(AssessmentStatus::PartiallyMet)
        ->and($r['Safeguarding approach']->stale['factLabel'])->toBe('Safeguarding policy');
});

it('only asks again about what changed, and never about a person’s own call', function () {
    $r = runJudged();
    $this->post("/tenders/{$this->tender->id}/assessments/{$r['Safeguarding approach']->id}/override", [
        'status' => 'met', 'reason' => 'Our new policy covers it', 'evidence_id' => $this->caseStudy->id,
    ])->assertSessionHasNoErrors();

    // Nothing changed: the earlier answers are reused, nothing is sent.
    $again = runJudged();
    expect($this->judge->asked)->toHaveCount(1)
        ->and($again['EMIS integration experience']->method)->toBe('ai')
        ->and($again['Safeguarding approach']->status)->toBe(AssessmentStatus::Met);

    // A new vault document: the AI answers are judged again, the person's call still isn't.
    judgeCompany(fn () => VaultDocument::factory()->create(['title' => 'Case study — Leeds SEND', 'category' => 'experience']));
    runJudged();
    expect($this->judge->asked[1])->toBe(['EMIS integration experience', 'Pay the Real Living Wage']);
});

it('leaves them for a person to judge when AI fails', function () {
    $this->judge->error = new RuntimeException('overloaded');
    $r = runJudged();

    expect($r['EMIS integration experience']->method)->toBe('user')
        ->and($r['EMIS integration experience']->summary)->toBe('Needs your judgement');
});

/** Checks proof like Claude, without calling the API. */
class FakeProofChecker extends ProofChecker
{
    public int $calls = 0;

    public array $answer = ['supports' => 'yes', 'reason' => 'It proves it.', 'confidence' => 90];

    public function enabled(): bool
    {
        return true;
    }

    protected function ask(string $system, string|array $content, array $schema, int $maxTokens = 16000, string $effort = 'medium'): array
    {
        $this->calls++;

        return [$this->answer, 800, 80];
    }
}

it('checks the proof a person picks for Met, and warns when it doesn’t support it', function () {
    $proof = new FakeProofChecker;
    $proof->answer = ['supports' => 'no', 'confidence' => 85,
        'reason' => 'You chose “Safeguarding policy” as proof for EMIS integration. That document is a policy, not evidence of EMIS integration.'];
    app()->instance(ProofChecker::class, $proof);
    $r = runJudged();

    $this->post("/tenders/{$this->tender->id}/assessments/{$r['EMIS integration experience']->id}/override", [
        'status' => 'met', 'reason' => 'We have done this', 'evidence_id' => $this->policy->id,
    ])->assertSessionHas('error', 'Result changed, but check the proof: '.$proof->answer['reason']);

    $a = judgeCompany(fn () => Assessment::find($r['EMIS integration experience']->id));
    expect($a->status)->toBe(AssessmentStatus::Met)
        ->and($a->override['proofCheck'])->toBe(['supports' => 'no', 'reason' => $proof->answer['reason'], 'confidence' => 85]);

    // Not met needs no proof, so nothing is checked.
    $this->post("/tenders/{$this->tender->id}/assessments/{$r['Safeguarding approach']->id}/override", [
        'status' => 'not_met', 'reason' => 'We don’t have one',
    ])->assertSessionHas('success', 'Result changed.');
    expect($proof->calls)->toBe(1);
});

it('says nothing extra when the proof supports it', function () {
    app()->instance(ProofChecker::class, $proof = new FakeProofChecker);
    $r = runJudged();

    $this->post("/tenders/{$this->tender->id}/assessments/{$r['EMIS integration experience']->id}/override", [
        'status' => 'met', 'reason' => 'Kent case study', 'evidence_id' => $this->caseStudy->id,
    ])->assertSessionHas('success', 'Result changed.');
    expect(judgeCompany(fn () => Assessment::find($r['EMIS integration experience']->id))->override['proofCheck']['supports'])->toBe('yes');
});

it('uses the cover read off the certificate when the profile doesn’t list it', function () {
    judgeCompany(function () {
        VaultDocument::factory()->create([
            'title' => 'Employer’s liability insurance', 'category' => 'insurance', 'expires_at' => now()->addYear()->toDateString(),
            'ai_reading' => ['kind' => 'el', 'details' => ['insurance_types' => [['type' => 'el', 'cover' => 10_000_000]]]],
        ]);
        judgeRequirement('Employer’s liability 10m', ['type' => 'insurance_min', 'kind' => 'employers', 'amount' => 10_000_000]);
        judgeRequirement('Professional indemnity 1m', ['type' => 'insurance_min', 'kind' => 'professional', 'amount' => 1_000_000]);
    });

    $a = runJudged();

    expect($a['Employer’s liability 10m']->status)->toBe(AssessmentStatus::Met)
        ->and($a['Employer’s liability 10m']->summary)->toBe('Employer’s liability cover is enough')
        ->and($a['Professional indemnity 1m']->status)->toBe(AssessmentStatus::Unknown);
});
