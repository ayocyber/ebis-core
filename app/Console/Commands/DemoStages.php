<?php

namespace App\Console\Commands;

use App\Enums\AuditCategory;
use App\Enums\RequirementCategory;
use App\Enums\TenderStage;
use App\Models\BidSection;
use App\Models\CompanyProfile;
use App\Models\Gap;
use App\Models\Requirement;
use App\Models\Tender;
use App\Models\TenderDecision;
use App\Models\User;
use App\Models\VaultDocument;
use App\Support\Ai\BidDrafter;
use App\Support\AuditLog;
use App\Support\Bid\BidWorkspace;
use App\Support\Bid\ChecklistBuilder;
use App\Support\Demo\SimplePdf;
use App\Support\Eligibility\EligibilityRunner;
use App\Support\Requirements\RequirementBook;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Tenders\TenderIntake;
use App\Support\Vault\VaultUploader;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * Fills one person's company with a demo: evidence in the vault, and five tenders each left
 * at a different stage (requirements, eligibility, go/no-go, bid writing, validation), made
 * through the app's own steps so every screen is real. Safe to run again: anything already
 * there (same vault title or tender reference) is skipped. Uses ProcurPilot (AI) when on.
 */
class DemoStages extends Command
{
    protected $signature = 'demo:stages {email : The person whose company gets the demo} {--sector= : "it" or "fm" (facilities); worked out from the company profile when left out}';

    protected $description = 'Load demo evidence and five tenders at different stages into one company';

    public function handle(CurrentTenant $current): int
    {
        $user = User::where('email', Str::lower((string) $this->argument('email')))->first();
        $tenant = $user?->tenants()->first();
        if ($user === null || $tenant === null) {
            $this->error('No such person, or they have no company yet. Sign up and finish the company step first.');

            return self::FAILURE;
        }

        $current->runAs($tenant, function () use ($user, $tenant) {
            $profile = CompanyProfile::first();
            $company = $profile?->legal_name ?: $tenant->name;
            $sector = $this->option('sector') ?: (preg_match('/\b(IT|ICT|tech|technology|digital|software|cyber|cloud|data)\b/i', (string) $profile?->sector.' '.$company) ? 'it' : 'fm');
            $this->info("Demo for {$company} ({$sector}), as {$user->email}");

            $this->evidence($company, $sector, $user);
            foreach (self::tenders($sector) as $i => $t) {
                try {
                    $this->tender($t, $user);
                } catch (Throwable $e) {
                    report($e);
                    $this->error("  {$t['ref']} stopped: {$e->getMessage()}");
                }
            }
        });

        $this->info('Demo loaded.');

        return self::SUCCESS;
    }

    // ---- Evidence ---------------------------------------------------------------------------

    private function evidence(string $company, string $sector, User $user): void
    {
        $have = VaultDocument::pluck('title')->map(fn ($t) => Str::lower((string) $t))->all();
        $uploader = app(VaultUploader::class);
        $year = (int) now()->format('Y');
        $start = now()->subMonths(2)->startOfMonth();
        $end = $start->copy()->addYear()->subDay();
        $cert = fn (string $title, string $body, string $issuer, string $ref) => (new SimplePdf)
            ->title($title)->para($body)
            ->facts(['Certificate holder' => $company, 'Certificate number' => $ref, 'Issued by' => $issuer,
                'Date of issue' => $start->format('j F Y'), 'Valid until' => $end->copy()->addYears(2)->format('j F Y')]);
        $insurance = fn (string $kind, string $cover, string $ref) => (new SimplePdf)
            ->title('Certificate of insurance')
            ->facts(['Insured' => $company, 'Insurer' => 'Hiscox Insurance Company Ltd', 'Policy number' => $ref, 'Cover' => $kind,
                'Limit of indemnity' => "{$cover} any one occurrence", 'Period of insurance' => $start->format('j F Y').' to '.$end->format('j F Y')])
            ->para("This certifies that the insured named above holds {$kind} cover with the limit shown, for the period of insurance stated.");

        $it = $sector === 'it';
        $docs = [
            ['Public liability insurance', 'insurance', $insurance('Public liability', '£5,000,000', 'HX-PL-'.$year.'101'), 'Hiscox Insurance Company Ltd', $end],
            ['Employer’s liability insurance', 'insurance', $insurance('Employer’s liability', '£10,000,000', 'HX-EL-'.$year.'102'), 'Hiscox Insurance Company Ltd', $end],
            ['Professional indemnity insurance', 'insurance', $insurance('Professional indemnity', '£2,000,000', 'HX-PI-'.$year.'103'), 'Hiscox Insurance Company Ltd', $end],
            ['ISO 9001 Certificate', 'certificate', $cert('ISO 9001:2015 Certificate of Registration', "The quality management system of {$company} has been assessed and found to conform to ISO 9001:2015 for the provision of ".($it ? 'IT support, networking and managed IT services.' : 'facilities management, repairs and maintenance services.'), 'BSI Assurance UK Ltd', 'FS '.random_int(700000, 799999)), 'BSI Assurance UK Ltd', $end->copy()->addYears(2)],
            $it
                ? ['Cyber Essentials Plus', 'certificate', $cert('Cyber Essentials Plus Certificate', "{$company} has been assessed against the Cyber Essentials Plus requirements and meets the standard.", 'IASME Consortium Ltd', 'IASME-CEP-'.random_int(100000, 999999)), 'IASME Consortium Ltd', $end]
                : ['CHAS SSIP accreditation', 'certificate', $cert('CHAS Advanced: Certificate of Accreditation', "{$company} has met the CHAS Advanced standard, including SSIP Stage 1 health and safety (CDM 2015 core criteria).", 'CHAS (Contractors Health and Safety Assessment Scheme)', 'CHAS-'.random_int(100000, 999999)), 'CHAS', $end],
            ['Health and safety policy', 'policy', (new SimplePdf)->title("{$company}: Health and Safety Policy")
                ->para('Statement of intent. We will provide safe working conditions, equipment and systems of work for all employees and others affected by our work, and the information, training and supervision they need.')
                ->bullets(['Responsibilities: the Managing Director has overall responsibility; site supervisors are responsible day to day.', 'Arrangements: risk assessments and method statements before every job; incident reporting within 24 hours; annual training.', 'Review: this policy is reviewed every year.'])
                ->facts(['Signed' => 'Managing Director', 'Date' => $start->format('j F Y'), 'Next review' => $start->copy()->addYear()->format('j F Y')]), null, null],
            ['Equality and diversity policy', 'policy', (new SimplePdf)->title("{$company}: Equality, Diversity and Inclusion Policy")
                ->para('We are committed to equality of opportunity and to complying with the Equality Act 2010. We do not discriminate on the grounds of any protected characteristic in recruitment, pay, training or promotion.')
                ->facts(['Approved by' => 'Board of Directors', 'Date' => $start->format('j F Y')]), null, null],
            ['Modern slavery statement', 'policy', (new SimplePdf)->title("{$company}: Modern Slavery Statement {$year}")
                ->para('We take a zero-tolerance approach to modern slavery and human trafficking. We check our supply chain, train managers to spot the signs, and have a whistleblowing route for concerns.'), null, null],
            ['Carbon Reduction Plan', 'policy', (new SimplePdf)->title("{$company}: Carbon Reduction Plan (PPN 06/21)")
                ->para('We are committed to achieving Net Zero emissions by 2050.')
                ->facts(['Baseline year' => (string) ($year - 3), 'Baseline emissions' => '142 tCO2e (Scopes 1, 2 and 3)', 'Current emissions' => '118 tCO2e', 'Target' => 'Net Zero by 2050'])
                ->para('Measures: electric vans for 40% of the fleet by '.($year + 2).', renewable electricity tariff, route planning to cut mileage.'), null, null],
            ['Annual accounts', 'financial', (new SimplePdf)->title("{$company}: Annual Report and Financial Statements")
                ->facts(['Year ended' => '31 March '.$year, 'Turnover' => '£2,410,000', 'Turnover (previous year)' => '£2,050,000', 'Operating profit' => '£212,000', 'EBITDA' => '£268,000', 'EBITDA (previous year)' => '£231,000', 'Accountant' => 'Harrow & Lyle Chartered Accountants'])
                ->para('The directors consider the company to be a going concern.'), 'Harrow & Lyle Chartered Accountants', null],
            $it
                ? ['Case study: Hamford District Council service desk', 'experience', (new SimplePdf)->title('Case study: IT service desk for Hamford District Council')
                    ->facts(['Client' => 'Hamford District Council', 'Contract' => 'IT service desk and desktop support for 900 staff', 'Value' => '£640,000', 'Period' => 'April '.($year - 3).' to March '.$year, 'Contact' => 'Jane Okafor, Head of ICT, jane.okafor@hamford.gov.uk'])
                    ->para('We ran a first-line and second-line service desk and on-site support across 11 council buildings. We resolved 78% of calls at first contact and met the 4-hour fix target for 98.6% of priority-one incidents. We migrated 900 devices to Windows 11 with no lost working days.'), 'Hamford District Council', null]
                : ['Case study: Greenway Housing repairs', 'experience', (new SimplePdf)->title('Case study: Responsive repairs for Greenway Housing Association')
                    ->facts(['Client' => 'Greenway Housing Association', 'Contract' => 'Responsive repairs and voids for 3,200 homes', 'Value' => '£820,000 a year', 'Period' => 'April '.($year - 3).' to March '.$year, 'Contact' => 'Mark Ellis, Asset Manager, mark.ellis@greenwayha.org.uk'])
                    ->para('We delivered emergency (4-hour), urgent (3-day) and routine (28-day) repairs in occupied homes, with 97% of jobs on time and 94% tenant satisfaction. Our multi-trade operatives carry ID and follow a customer charter in every home.'), 'Greenway Housing Association', null],
        ];

        foreach ($docs as [$title, $category, $pdf, $issuer, $expires]) {
            if (in_array(Str::lower($title), $have, true)) {
                $this->line("  vault: {$title} (already there)");

                continue;
            }
            $file = self::file(Str::slug($title).'.pdf', $pdf->render());
            $uploader->store($file, array_filter([
                'title' => $title, 'category' => $category, 'issuer' => $issuer,
                'issued_at' => $start->toDateString(), 'expires_at' => $expires?->toDateString(),
            ], fn ($v) => $v !== null), $user);
            $this->line("  vault: {$title}");
        }
    }

    // ---- Tenders ----------------------------------------------------------------------------

    /** @param array<string, mixed> $t */
    private function tender(array $t, User $user): void
    {
        if (Tender::withTrashed()->where('reference', $t['ref'])->exists()) {
            $this->line("  tender {$t['ref']}: already there");

            return;
        }
        $this->line("  tender {$t['ref']} → {$t['stage']}");

        $tender = app(TenderIntake::class)->create([
            'title' => $t['title'], 'reference' => $t['ref'], 'buyer_name' => $t['buyer'], 'buyer_type' => $t['type'],
            'buyer_location' => $t['where'], 'sector' => $t['sector'], 'estimated_value' => $t['value'],
            'deadline' => now()->addDays($t['days'])->setTime(12, 0), 'clarification_deadline' => now()->addDays($t['days'] - 10)->setTime(12, 0),
            'lots' => 1, 'summary' => $t['summary'],
        ], [self::file('ITT - '.$t['ref'].'.pdf', self::itt($t)->render())], $user, allowDuplicate: true);

        if ($t['stage'] === 'requirements') {
            return;
        }

        $book = app(RequirementBook::class);
        $suggested = Requirement::suggested()->where('tender_id', $tender->id)->orderBy('created_at')->get()->all();
        $book->confirm($tender, $suggested, $user);
        $runner = app(EligibilityRunner::class);
        $run = $runner->run($tender->fresh() ?? $tender, $user);
        if ($t['stage'] === 'eligibility') {
            return;
        }

        // Go / No-Go: bid, accepting the open mandatory gaps as conditions (as on the decision screen).
        $open = Gap::where('tender_id', $tender->id)->where('status', '!=', 'closed')
            ->whereHas('requirement', fn ($q) => $q->where('category', RequirementCategory::Mandatory->value)->whereNotNull('confirmed_at'))
            ->pluck('id')->all();
        TenderDecision::create(['tender_id' => $tender->id, 'run_id' => $run->id, 'outcome' => 'proceed',
            'reason' => $t['reason'], 'acknowledged_blockers' => $open, 'conditions' => [], 'decided_by' => $user->id]);
        $tender->refresh()->forceFill(['stage' => TenderStage::Compliance])->save();
        AuditLog::record(AuditCategory::Decision, 'decided to bid for', $tender->label(), "“{$t['reason']}”", $tender, $user, $tender->id);
        app(BidWorkspace::class)->ensure($tender);
        if ($t['stage'] === 'decision') {
            return;
        }

        // Bid writing: ProcurPilot drafts some sections (all of them for the one at validation).
        $sections = BidSection::where('tender_id', $tender->id)->orderBy('position')->get();
        $toDraft = $t['stage'] === 'validation' ? $sections : $sections->take(2);
        foreach ($toDraft as $section) {
            $this->draft($tender, $section, $user, $runner);
        }
        if ($t['stage'] === 'validation') {
            BidSection::where('tender_id', $tender->id)->whereNotNull('body')->where('body', '!=', '')->update(['status' => 'complete']);
            app(ChecklistBuilder::class)->sync($tender);
            $tender->forceFill(['stage' => TenderStage::Validation])->save();
        } else {
            $tender->forceFill(['stage' => TenderStage::Drafting])->save();
        }
    }

    private function draft(Tender $tender, BidSection $section, User $user, EligibilityRunner $runner): void
    {
        $drafter = app(BidDrafter::class);
        if (! $drafter->enabled()) {
            $section->forceFill(['body' => "Our response to “{$section->title}” goes here.", 'status' => 'drafting'])->save();

            return;
        }
        $reqs = Requirement::confirmed()->whereIn('id', $section->requirement_ids)->orderBy('code')->get();
        $assessments = $runner->latestRun($tender)?->assessments->keyBy('requirement_id') ?? collect();
        try {
            $d = $drafter->draft($tender, $section, $reqs, $assessments, CompanyProfile::first(), VaultDocument::current()->get());
        } catch (Throwable $e) {
            report($e);
            $this->warn("    draft failed: {$section->title}");

            return;
        }
        $section->forceFill(['body' => $d['body'], 'status' => 'drafting', 'ai_draft' => [
            'missing' => $d['missing'], 'commitments' => $d['commitments'], 'unknownCitations' => $d['unknownCitations'],
            'overLimit' => $d['overLimit'], 'declareAi' => $d['declareAi'], 'words' => $d['words'],
            'costUsd' => $d['cost_usd'], 'at' => now()->toIso8601ZuluString(),
        ]])->save();
        $section->versions()->create(['label' => 'Drafted by ProcurPilot', 'body' => $d['body'], 'by_name' => 'ProcurPilot for '.$user->name]);
        $this->line("    drafted: {$section->title} ({$d['words']} words)");
    }

    /** @param array<string, mixed> $t */
    private static function itt(array $t): SimplePdf
    {
        $pdf = (new SimplePdf)
            ->title($t['buyer'])
            ->heading("Invitation to Tender: {$t['title']}")
            ->facts(['Reference' => $t['ref'], 'Procedure' => 'Open procedure under the Procurement Act 2023',
                'Estimated value' => '£'.number_format($t['value']).' (excluding VAT)', 'Tender deadline' => now()->addDays($t['days'])->format('j F Y').', 12:00'])
            ->heading('1. Introduction')->para($t['summary'])
            ->heading('2. Submission instructions')
            ->bullets(['Submit through the buyer’s e-tendering portal by the deadline. Late tenders will not be considered.',
                'Answers must not exceed the word limit for each question.', 'Bidders must declare any use of artificial intelligence (AI) tools in preparing their response.'])
            ->heading('3. Selection criteria (pass or fail)')
            ->para('A bidder who fails any criterion below will not have its tender evaluated.');
        foreach ($t['selection'] as $i => $s) {
            $pdf->para('SC'.($i + 1).' '.$s);
        }
        $pdf->newPage()->heading('4. Award criteria')
            ->para('Tenders that pass selection are evaluated on quality (70%) and price (30%). Quality questions are scored 0 to 4, then weighted.');
        foreach ($t['quality'] as $i => [$q, $weight, $words]) {
            $pdf->para('Q'.($i + 1)." ({$weight}% of the total score, maximum {$words} words). {$q}");
        }

        return $pdf;
    }

    private static function file(string $name, string $bytes): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'demo');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    /** @return list<array<string, mixed>> */
    private static function tenders(string $sector): array
    {
        $common = [
            'Insurance. Employer’s liability of at least £10,000,000, public liability of at least £5,000,000 and professional indemnity of at least £1,000,000.',
            'Quality management. ISO 9001 certification, or an equivalent quality management system.',
            'Health and safety. A written health and safety policy, signed by a director and reviewed in the last 12 months.',
            'Environmental management. ISO 14001 certification, or an equivalent certified environmental management system.',
            'Carbon reduction. A Carbon Reduction Plan (PPN 06/21) committing to Net Zero by 2050.',
            'Fair work. All staff working on the contract are paid at least the Real Living Wage.',
        ];
        $q = fn (string $a, string $b) => [[$a, 30, 750], [$b, 25, 500], ['Describe the social value you will deliver for local people through this contract.', 15, 500]];

        if ($sector === 'it') {
            $cyber = 'Cyber security. Cyber Essentials Plus certification valid on the tender deadline.';

            return [
                ['stage' => 'validation', 'ref' => 'WCC/ICT/2027/031', 'title' => 'Cloud hosting and support for the council website', 'buyer' => 'Westvale County Council', 'type' => 'local', 'where' => 'Westvale, South West', 'sector' => 'Cloud hosting', 'value' => 260000, 'days' => 18,
                    'summary' => 'Host, secure and support the council’s public website and online forms on a UK cloud platform for three years, with 99.9% availability.',
                    'selection' => ['Financial standing. Minimum annual turnover of £600,000 in each of the last two years.', ...$common, $cyber],
                    'quality' => $q('Describe how you will host and support the website to meet 99.9% availability.', 'Describe how you will migrate the website without disruption to residents.'),
                    'reason' => 'Strong fit: cloud support is our core service.'],
                ['stage' => 'drafting', 'ref' => 'NBC/ICT/2027/014', 'title' => 'Managed Wi-Fi and network support for 12 libraries', 'buyer' => 'Northbridge Borough Council', 'type' => 'local', 'where' => 'Northbridge, North West', 'sector' => 'ICT infrastructure', 'value' => 480000, 'days' => 26,
                    'summary' => 'Replace public and staff Wi-Fi across 12 libraries and provide a 36-month managed support service with a 4-hour fix for priority faults.',
                    'selection' => ['Financial standing. Minimum annual turnover of £900,000 in each of the last two years.', ...$common, $cyber, 'Safeguarding. Engineers working in libraries hold an enhanced DBS check.'],
                    'quality' => $q('Describe how you will install and support the Wi-Fi with minimal disruption to library users.', 'Describe how you will meet the 4-hour fix for priority-one faults.'),
                    'reason' => 'Good fit; ISO 14001 to be completed before submission.'],
                ['stage' => 'decision', 'ref' => 'KNT/DIG/2027/009', 'title' => 'Microsoft 365 migration and support', 'buyer' => 'Kingsmead NHS Foundation Trust', 'type' => 'nhs', 'where' => 'Kingsmead, Midlands', 'sector' => 'Digital workplace', 'value' => 350000, 'days' => 33,
                    'summary' => 'Migrate 2,400 staff mailboxes and files to Microsoft 365 and provide 24 months of support, meeting the NHS Data Security and Protection Toolkit.',
                    'selection' => ['Financial standing. Minimum annual turnover of £700,000 in each of the last two years.', ...$common, $cyber, 'Data protection. The bidder meets the NHS Data Security and Protection Toolkit standard.'],
                    'quality' => $q('Describe your migration plan, including how you will protect patient data.', 'Describe the support service and how you will train staff.'),
                    'reason' => 'Fits our migration experience; DSPT to be confirmed.'],
                ['stage' => 'eligibility', 'ref' => 'AAT/IT/2027/004', 'title' => 'Cyber security monitoring for 14 schools', 'buyer' => 'Ashford Academies Trust', 'type' => 'education', 'where' => 'Ashford, South East', 'sector' => 'Cyber security', 'value' => 190000, 'days' => 40,
                    'summary' => 'Monitor networks and devices across 14 schools for cyber threats, with incident response and termly reports to trustees.',
                    'selection' => ['Financial standing. Minimum annual turnover of £400,000 in each of the last two years.', ...$common, $cyber, 'Information security. ISO/IEC 27001 certification.', 'Safeguarding. Staff with access to school systems hold an enhanced DBS check.'],
                    'quality' => $q('Describe how you will detect and respond to cyber incidents in schools.', 'Describe how you will report to trustees and help schools improve.')],
                ['stage' => 'requirements', 'ref' => 'RDC/ICT/2027/022', 'title' => 'IT service desk and end-user support', 'buyer' => 'Riverside District Council', 'type' => 'local', 'where' => 'Riverside, East of England', 'sector' => 'IT services', 'value' => 540000, 'days' => 47,
                    'summary' => 'Provide a first- and second-line IT service desk and on-site support for 1,100 council staff for four years.',
                    'selection' => ['Financial standing. Minimum annual turnover of £1,000,000 in each of the last two years.', ...$common, $cyber, 'Experience. Two similar service desk contracts for public bodies in the last five years.'],
                    'quality' => $q('Describe how you will run the service desk to resolve most calls at first contact.', 'Describe how you will take over the service from the current supplier.')],
            ];
        }

        $ssip = 'Health and safety accreditation. SSIP accreditation (e.g. CHAS or SafeContractor).';

        return [
            ['stage' => 'validation', 'ref' => 'WCC/FM/2027/031', 'title' => 'Grounds maintenance for parks and open spaces', 'buyer' => 'Westvale County Council', 'type' => 'local', 'where' => 'Westvale, South West', 'sector' => 'Grounds maintenance', 'value' => 310000, 'days' => 18,
                'summary' => 'Grass cutting, hedge and shrub care, litter picking and play-area inspections across 22 parks for three years.',
                'selection' => ['Financial standing. Minimum annual turnover of £700,000 in each of the last two years.', ...$common, $ssip],
                'quality' => $q('Describe how you will deliver the grounds maintenance schedule across all 22 parks.', 'Describe how you will keep the public and your staff safe while working in parks.'),
                'reason' => 'Strong fit: grounds work is part of our FM service.'],
            ['stage' => 'drafting', 'ref' => 'NBC/FM/2027/014', 'title' => 'Reactive repairs and maintenance for 40 schools', 'buyer' => 'Northbridge Borough Council', 'type' => 'local', 'where' => 'Northbridge, North West', 'sector' => 'Repairs and maintenance', 'value' => 620000, 'days' => 26,
                'summary' => 'Emergency, urgent and routine building repairs across 40 maintained schools for four years, with a 4-hour emergency response.',
                'selection' => ['Financial standing. Minimum annual turnover of £1,000,000 in each of the last two years.', ...$common, $ssip, 'Safeguarding. Operatives working in schools hold an enhanced DBS check.'],
                'quality' => $q('Describe how you will deliver repairs in schools with minimal disruption to pupils.', 'Describe how you will meet the 4-hour emergency response.'),
                'reason' => 'Good fit; ISO 14001 to be completed before submission.'],
            ['stage' => 'decision', 'ref' => 'KNT/FM/2027/009', 'title' => 'Cleaning services for three hospital admin buildings', 'buyer' => 'Kingsmead NHS Foundation Trust', 'type' => 'nhs', 'where' => 'Kingsmead, Midlands', 'sector' => 'Cleaning', 'value' => 280000, 'days' => 33,
                'summary' => 'Daily and periodic cleaning of three non-clinical administration buildings for three years, to the National Standards of Healthcare Cleanliness.',
                'selection' => ['Financial standing. Minimum annual turnover of £600,000 in each of the last two years.', ...$common, $ssip],
                'quality' => $q('Describe how you will meet the National Standards of Healthcare Cleanliness.', 'Describe how you will recruit, train and supervise cleaning staff.'),
                'reason' => 'Fits our cleaning work; NHS cleanliness standards to be evidenced.'],
            ['stage' => 'eligibility', 'ref' => 'AAT/FM/2027/004', 'title' => 'Security guarding at three council depots', 'buyer' => 'Ashford District Council', 'type' => 'local', 'where' => 'Ashford, South East', 'sector' => 'Security', 'value' => 240000, 'days' => 40,
                'summary' => 'Manned guarding, patrols and key holding at three council depots, 24 hours a day, for three years.',
                'selection' => ['Financial standing. Minimum annual turnover of £500,000 in each of the last two years.', ...$common, $ssip, 'Licensing. Every officer holds an SIA licence, and the company is an SIA Approved Contractor.'],
                'quality' => $q('Describe how you will provide 24-hour guarding and patrols at the depots.', 'Describe how you will respond to incidents and report them to the council.')],
            ['stage' => 'requirements', 'ref' => 'RDC/FM/2027/022', 'title' => 'Planned maintenance of heating and water systems', 'buyer' => 'Riverside District Council', 'type' => 'local', 'where' => 'Riverside, East of England', 'sector' => 'Building services', 'value' => 450000, 'days' => 47,
                'summary' => 'Planned maintenance of boilers, heating and water systems in 30 council buildings, including Legionella (L8) risk control, for four years.',
                'selection' => ['Financial standing. Minimum annual turnover of £900,000 in each of the last two years.', ...$common, $ssip, 'Gas safety. Engineers are Gas Safe registered.'],
                'quality' => $q('Describe how you will plan and deliver the maintenance programme.', 'Describe how you will control Legionella risk in line with ACoP L8.')],
        ];
    }
}
