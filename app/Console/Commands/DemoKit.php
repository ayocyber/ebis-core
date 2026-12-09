<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\VaultDocument;
use App\Support\Demo\SimplePdf;
use App\Support\Tenancy\CurrentTenant;
use App\Support\Vault\VaultUploader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * A demo kit for showing ProcurPilot end to end: realistic evidence documents for the
 * fictional demo company Bluewave Networks Ltd (see DemoSeeder), a fictional council
 * tender pack written to match them, two files for live "catch" moments, and a script.
 *
 *   php artisan demo:kit --path="C:/Users/me/Documents/ProcurPilot demo kit"
 *   php artisan demo:kit --refresh-vault     also puts the real-looking files into Bluewave's vault
 *
 * Every company, person and number in it is made up.
 */
class DemoKit extends Command
{
    protected $signature = 'demo:kit {--path= : Folder to write the kit to} {--refresh-vault : Replace Bluewave\'s placeholder vault files with these and check them again (uses AI when on)}';

    protected $description = 'Write a demo kit: Bluewave evidence, a matching tender pack and a demo script';

    public function handle(CurrentTenant $current, VaultUploader $uploader): int
    {
        $root = rtrim((string) ($this->option('path') ?: storage_path('app/demo-kit')), '/\\');
        foreach (['1 Tender pack - Northbridge Council', '2 Bluewave evidence (already in the vault)', '3 Upload live during the demo'] as $dir) {
            @mkdir("{$root}/{$dir}", 0777, true);
        }

        foreach (self::tenderPack() as $name => $pdf) {
            file_put_contents("{$root}/1 Tender pack - Northbridge Council/{$name}", $pdf->render());
        }
        $evidence = self::evidence();
        foreach ($evidence as $e) {
            file_put_contents("{$root}/2 Bluewave evidence (already in the vault)/{$e['file']}", $e['bytes']);
        }
        file_put_contents("{$root}/3 Upload live during the demo/ISO 14001 Certificate.pdf", self::iso14001()->render());
        file_put_contents("{$root}/3 Upload live during the demo/Public Liability Certificate.pdf", self::wrongInsurance()->render());
        file_put_contents("{$root}/DEMO SCRIPT.txt", self::script());
        $this->info("Demo kit written to {$root}");

        if ($this->option('refresh-vault')) {
            $this->refreshVault($evidence, $current, $uploader);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<array{title: string, file: string, bytes: string, ext: string, mime: string, fields: array<string, mixed>}>  $evidence
     */
    private function refreshVault(array $evidence, CurrentTenant $current, VaultUploader $uploader): void
    {
        $tenant = Tenant::where('name', 'Bluewave Networks Ltd')->first();
        if ($tenant === null) {
            $this->error('No Bluewave Networks Ltd company. Run: php artisan db:seed --class=DemoSeeder');

            return;
        }

        $current->runAs($tenant, function () use ($evidence, $uploader, $tenant) {
            foreach ($evidence as $e) {
                $doc = VaultDocument::current()->whereIn('title', array_filter([$e['title'], $e['fields']['title'] ?? null]))->first();
                if ($doc === null) {
                    $this->warn("  Not in the vault, skipped: {$e['title']}");

                    continue;
                }
                $path = "tenants/{$tenant->id}/vault/".Str::uuid().'.'.$e['ext'];
                Storage::disk($doc->disk)->put($path, $e['bytes']);
                $doc->forceFill([
                    ...$e['fields'],
                    'file_name' => $e['file'], 'mime_type' => $e['mime'], 'size_bytes' => strlen($e['bytes']),
                    'path' => $path, 'sha256' => hash('sha256', $e['bytes']),
                    'ai_reading' => null, 'check_status' => null, 'check_notes' => null, 'checked_at' => null,
                ])->save();
                $doc->facts()->update(['expires_at' => $doc->expires_at, 'issued_at' => $doc->issued_at]);

                $uploader->check($doc);
                $doc->refresh();
                $this->line(sprintf('  %-46s %s', $e['title'], $doc->check_status ?? '-'));
            }
        });
    }

    /** @return array<string, SimplePdf> */
    private static function tenderPack(): array
    {
        $itt = (new SimplePdf)
            ->title('Northbridge Borough Council')
            ->heading('Invitation to Tender: Corporate network refresh and managed Wi-Fi')
            ->facts(['Reference' => 'NBC/ICT/2027/014', 'Procedure' => 'Open procedure under the Procurement Act 2023',
                'Estimated value' => '£1,100,000 over four years (excluding VAT)', 'Contract term' => '4 years, with an option to extend by 1 year',
                'Tender deadline' => '12:00 on Friday 15 January 2027', 'Clarification deadline' => '12:00 on Friday 1 January 2027'])
            ->heading('1. Introduction')
            ->para('Northbridge Borough Council ("the Council") invites tenders for the replacement of its corporate local area network and Wi-Fi across 14 buildings, including the Civic Centre, 8 libraries and 5 children’s centres, followed by a managed support service. About 1,600 staff and 400,000 public library visitors a year use these networks.')
            ->heading('2. Submission instructions')
            ->bullets([
                'Tenders must be submitted through the Council’s e-tendering portal by the tender deadline. Late tenders will not be considered.',
                'Tenders must be written in English and priced in pounds sterling.',
                'Answers must not exceed the word limit for each question. Text beyond the limit will not be read or scored.',
                'Bidders are required to declare their use of artificial intelligence (AI) tools in preparing their response, in Section 6 of the form of tender, and remain fully responsible for the accuracy of all information provided.',
                'Clarification questions must be raised through the portal before the clarification deadline. Answers will be shared with all bidders.',
            ])
            ->heading('3. Selection criteria (pass or fail)')
            ->para('Bidders must meet every selection criterion below. A bidder who fails any criterion will not have its tender evaluated.')
            ->para('SC1 Financial standing. The bidder must have a minimum annual turnover of £1,000,000 in each of the last two financial years, shown in audited accounts.')
            ->para('SC2 Insurance. The bidder must hold, or commit to hold from contract award, employer’s liability insurance of at least £10,000,000, public liability insurance of at least £5,000,000 and professional indemnity insurance of at least £2,000,000.')
            ->para('SC3 Cyber security. The bidder must hold Cyber Essentials Plus certification that is valid on the tender deadline.')
            ->para('SC4 Information security. The bidder must hold ISO/IEC 27001 certification for an information security management system covering the services offered.')
            ->para('SC5 Environmental management. The bidder must hold ISO 14001 certification, or an equivalent independently certified environmental management system.')
            ->para('SC6 Technical experience. The bidder must provide two examples of contracts of similar scope (network or Wi-Fi installation and support) delivered for public sector bodies in the last five years, each with a value of at least £500,000.')
            ->para('SC7 Health and safety. The bidder must have a written health and safety policy, signed by a director and reviewed in the last 12 months.')
            ->para('SC8 Safeguarding. All staff working in libraries and children’s centres must hold an enhanced DBS check before starting work on site.')
            ->para('SC9 Fair work. The bidder must pay all staff working on this contract at least the Real Living Wage.')
            ->newPage()
            ->heading('4. Award criteria')
            ->para('Tenders that pass selection will be evaluated on quality (60%), price (30%) and social value (10%). Quality and social value answers are scored 0 to 4 as below, then weighted.')
            ->bullets([
                '4 Excellent: a comprehensive answer that addresses every element of the question with specific, evidenced detail.',
                '3 Good: addresses every element with some evidence; minor gaps.',
                '2 Satisfactory: addresses most elements; limited evidence.',
                '1 Poor: addresses some elements; little or no evidence.',
                '0 Unacceptable: no answer, or the answer does not address the question.',
            ])
            ->para('Price is scored by comparing each bidder’s total four-year price with the lowest compliant price.')
            ->heading('5. Timetable')
            ->facts(['Tender published' => '8 December 2026', 'Clarification deadline' => '1 January 2027', 'Tender deadline' => '15 January 2027',
                'Evaluation' => '18 to 29 January 2027', 'Contract award' => 'February 2027', 'Contract start' => '1 April 2027']);

        $spec = (new SimplePdf)
            ->title('Specification: corporate network refresh and managed Wi-Fi')
            ->facts(['Reference' => 'NBC/ICT/2027/014'])
            ->heading('1. Scope')
            ->para('The supplier will design, supply, install and support a new wired and wireless network across 14 Council buildings: the Civic Centre (about 900 users), 8 libraries and 5 children’s centres.')
            ->heading('2. Installation')
            ->bullets([
                'Replace all access switches and core switching at the Civic Centre, with resilient uplinks.',
                'Install Wi-Fi 6E access points in all 14 buildings, with separate staff, public and guest networks.',
                'Apply content filtering on the public network that meets the Council’s safeguarding policy.',
                'Carry out work in libraries and children’s centres outside opening hours, so public services are not interrupted.',
                'Complete the installation within 6 months of contract start.',
            ])
            ->heading('3. Managed service')
            ->bullets([
                '24/7 monitoring of all network equipment.',
                'Priority 1 faults (a building without network access) fixed within 4 hours.',
                'A named service manager and monthly service review meetings with performance reports.',
                'Quarterly patching and firmware updates, agreed with the Council’s change board.',
            ])
            ->heading('4. Security')
            ->para('The supplier must follow the NCSC Cyber Assessment Framework principles, keep all Council data in the UK, and report any security incident to the Council within 24 hours.')
            ->heading('5. Exit')
            ->para('At the end of the contract the supplier must hand over all configurations, documentation and administrator credentials, and support a transfer to a new supplier for up to 3 months.');

        $questions = (new SimplePdf)
            ->title('Quality and social value questions')
            ->facts(['Reference' => 'NBC/ICT/2027/014'])
            ->para('Answer each question in the response document. Word limits are strict.')
            ->heading('Q1 Implementation plan (20% of the total marks, 1,000 words)')
            ->para('Describe how you will install the new network across all 14 buildings within 6 months, including phasing, out-of-hours working, testing and how you will avoid disruption to public services.')
            ->heading('Q2 Service management (15%, 750 words)')
            ->para('Describe how you will deliver the managed service, including monitoring, fault response against the 4-hour fix target, reporting and continuous improvement.')
            ->heading('Q3 Security (15%, 750 words)')
            ->para('Describe how you will keep the Council’s network and data secure during installation and support, including staff vetting, access control and incident response.')
            ->heading('Q4 Team and experience (10%, 500 words)')
            ->para('Describe the team who will deliver the contract, their qualifications and relevant experience, and give examples of similar public sector work.')
            ->heading('Q5 Social value (10%, 500 words)')
            ->para('Describe the social value you will deliver through this contract in Northbridge, such as apprenticeships, local spending and fair work. Commitments will become contract KPIs.');

        return [
            '01 ITT - Instructions and selection criteria.pdf' => $itt,
            '02 Specification.pdf' => $spec,
            '03 Quality and social value questions.pdf' => $questions,
        ];
    }

    /**
     * Bluewave's evidence, matching the company profile and DemoSeeder.
     *
     * @return list<array{title: string, file: string, bytes: string, ext: string, mime: string, fields: array<string, mixed>}>
     */
    private static function evidence(): array
    {
        $docs = [];
        $add = function (string $title, string $file, SimplePdf $pdf, array $fields) use (&$docs) {
            $docs[] = ['title' => $title, 'file' => $file, 'bytes' => $pdf->render(), 'ext' => 'pdf', 'mime' => 'application/pdf', 'fields' => $fields];
        };

        $add('Certificate of Incorporation', 'Certificate of Incorporation.pdf', (new SimplePdf)
            ->title('CERTIFICATE OF INCORPORATION OF A PRIVATE LIMITED COMPANY')
            ->facts(['Company number' => '08812345'])
            ->para('The Registrar of Companies for England and Wales hereby certifies that BLUEWAVE NETWORKS LTD is this day incorporated under the Companies Act 2006 as a private company, that the company is limited by shares, and that the situation of its registered office is in England and Wales.')
            ->para('Given at Companies House, Cardiff, on 14 March 2013.')
            ->para('Registrar of Companies for England and Wales'),
            ['issuer' => 'Companies House', 'reference' => '08812345', 'issued_at' => '2013-03-14', 'expires_at' => null]);

        $add('Confirmation statement 2025', 'Confirmation Statement 2026.pdf', (new SimplePdf)
            ->title('Confirmation statement (CS01)')
            ->facts(['Company name' => 'Bluewave Networks Ltd', 'Company number' => '08812345', 'Confirmation date' => '14 March 2026',
                'Date filed' => '20 March 2026', 'Next statement due' => '28 March 2027'])
            ->para('The company confirms that all information required to be delivered to the Registrar in respect of the confirmation period ending 14 March 2026 has been delivered or is being delivered at the same time as this statement.')
            ->facts(['Registered office' => 'Kelham Island, Sheffield, South Yorkshire', 'Principal activity (SIC 61900)' => 'Other telecommunications activities',
                'Persons with significant control' => 'Michael Hart (over 50% of shares)'])
            ->para('Filed electronically at Companies House on 20 March 2026. Document ID: X9KQ4R2B. Signed: Michael Hart, Director.'),
            ['title' => 'Confirmation statement 2026', 'issuer' => 'Companies House', 'reference' => 'CS01', 'issued_at' => '2026-03-20', 'expires_at' => '2027-03-28',
                'summary' => 'Annual confirmation of company details, made up to 14 March 2026. Next due 28 March 2027.']);

        $add('Cyber Essentials Plus', 'Cyber Essentials Plus 2026.pdf', (new SimplePdf)
            ->title('Cyber Essentials Plus: Certificate of Assurance')
            ->para('This is to certify that BLUEWAVE NETWORKS LTD has been independently assessed and meets the requirements of the Cyber Essentials Plus scheme.')
            ->facts(['Certificate number' => 'IASME-CEP-024417', 'Scope' => 'Whole organisation', 'Date of certification' => '1 November 2026',
                'Recertification due' => '31 October 2027', 'Certification body' => 'IASME Consortium Ltd', 'Assessor' => 'Northern Cyber Assurance Ltd']),
            ['issuer' => 'IASME Consortium', 'reference' => 'IASME-CEP-024417', 'issued_at' => '2026-11-01', 'expires_at' => '2027-10-31',
                'summary' => 'Independently audited Cyber Essentials Plus, whole organisation. Renew every 12 months.']);

        $add('ISO/IEC 27001', 'ISO 27001 Certificate.pdf', (new SimplePdf)
            ->title('Certificate of Registration: ISO/IEC 27001:2022')
            ->para('This is to certify that BLUEWAVE NETWORKS LTD, Kelham Island, Sheffield, operates an Information Security Management System which complies with the requirements of ISO/IEC 27001:2022 for the following scope:')
            ->para('The design, installation, monitoring and support of enterprise network infrastructure and managed network services for public and private sector clients.')
            ->facts(['Certificate number' => 'IS 742219', 'Original registration' => '10 April 2019', 'Effective date' => '10 April 2025',
                'Expiry date' => '9 April 2028', 'Issued by' => 'BSI Assurance UK Ltd (UKAS accredited, UKAS management systems 003)'])
            ->para('Signed: Helen Price, Managing Director, Assurance, for and on behalf of BSI.'),
            ['issuer' => 'BSI', 'reference' => 'IS 742219', 'issued_at' => '2025-04-10', 'expires_at' => '2028-04-09']);

        $add('ISO 9001', 'ISO 9001 Certificate.pdf', (new SimplePdf)
            ->title('Certificate of Registration: ISO 9001:2015')
            ->para('This is to certify that BLUEWAVE NETWORKS LTD operates a Quality Management System which complies with the requirements of ISO 9001:2015 for the following scope:')
            ->para('Design, installation and support of network and Wi-Fi infrastructure.')
            ->facts(['Certificate number' => 'FS 701223', 'Effective date' => '1 December 2024', 'Expiry date' => '30 November 2027',
                'Issued by' => 'BSI Assurance UK Ltd (UKAS accredited, UKAS management systems 003)'])
            ->para('Signed: Helen Price, Managing Director, Assurance, for and on behalf of BSI.'),
            ['issuer' => 'BSI', 'reference' => 'FS 701223', 'issued_at' => '2024-12-01', 'expires_at' => '2027-11-30']);

        $add('Cisco partner certificate', 'Cisco Partner Certificate.pdf', (new SimplePdf)
            ->title('Cisco Partner Program: Select Integrator')
            ->para('Bluewave Networks Ltd is recognised as a Cisco Select Integrator partner in the United Kingdom, with specialisations in Enterprise Networking.')
            ->facts(['Partner ID' => 'SEL-UK-118402', 'Valid from' => '15 January 2026', 'Valid until' => '15 January 2027'])
            ->para('Issued digitally through the Cisco Partner Program portal. Verify at the Cisco Partner Locator using the partner ID.'),
            ['issuer' => 'Cisco Systems', 'reference' => 'SEL-UK-118402', 'issued_at' => '2026-01-15', 'expires_at' => '2027-01-15']);

        $insurance = fn (string $type, string $policy, string $limit, string $from, string $to) => (new SimplePdf)
            ->title("Certificate of insurance: {$type}")
            ->facts(['Insured' => 'Bluewave Networks Ltd', 'Address' => 'Kelham Island, Sheffield, South Yorkshire', 'Insurer' => 'Hiscox Insurance Company Ltd',
                'Policy number' => $policy, 'Period of insurance' => "{$from} to {$to} (both days inclusive)", 'Limit of indemnity' => $limit])
            ->para('We confirm that the above policy is in force for the period shown, subject to its terms, conditions and exclusions.')
            ->para('Signed: Rachel Moore, Underwriting Manager, for and on behalf of Hiscox Insurance Company Ltd.');

        $add('Employer’s liability insurance', 'Employers Liability Certificate.pdf',
            $insurance('Employer’s liability', 'HX-EL-5562104', '£10,000,000 any one occurrence', '2 March 2026', '1 March 2027'),
            ['issuer' => 'Hiscox', 'reference' => '£10m any one occurrence', 'issued_at' => '2026-03-02', 'expires_at' => '2027-03-01']);
        $add('Professional indemnity insurance', 'PI Insurance Schedule.pdf',
            $insurance('Professional indemnity', 'HX-PI-5562105', '£2,000,000 in the aggregate', '2 March 2026', '1 March 2027'),
            ['issuer' => 'Hiscox', 'reference' => '£2m aggregate', 'issued_at' => '2026-03-02', 'expires_at' => '2027-03-01']);
        $add('Public liability insurance', 'Public Liability Schedule.pdf',
            $insurance('Public liability', 'HX-PL-5562106', '£5,000,000 any one occurrence', '29 November 2026', '28 November 2027'),
            ['issuer' => 'Hiscox', 'reference' => '£5m any one occurrence', 'issued_at' => '2026-11-29', 'expires_at' => '2027-11-28',
                'summary' => 'Public liability cover of £5m, renewed to 28 Nov 2027.']);

        $add('Audited accounts FY23–FY25', 'Audited Accounts FY23-FY25.pdf', (new SimplePdf)
            ->title('Bluewave Networks Ltd: Annual report and audited financial statements')
            ->facts(['Company number' => '08812345', 'Year end' => '31 March 2025', 'Auditor' => 'Hartley & Co., Chartered Accountants (ICAEW)'])
            ->heading('Three-year summary')
            ->facts(['Turnover year ended 31 March 2023 (FY23)' => '£1,310,000', 'Turnover year ended 31 March 2024 (FY24)' => '£1,580,000',
                'Turnover year ended 31 March 2025 (FY25)' => '£1,910,000', 'Profit before tax FY25' => '£214,000', 'Net assets at 31 March 2025' => '£688,000'])
            ->heading('Profit and loss account (years ended 31 March)')
            ->facts(['Turnover' => 'FY25 £1,910,000 | FY24 £1,580,000 | FY23 £1,310,000', 'Cost of sales' => 'FY25 £1,146,000 | FY24 £964,000 | FY23 £812,000',
                'Gross profit' => 'FY25 £764,000 | FY24 £616,000 | FY23 £498,000', 'Administrative expenses' => 'FY25 £550,000 | FY24 £468,000 | FY23 £401,000',
                'Profit before tax' => 'FY25 £214,000 | FY24 £148,000 | FY23 £97,000', 'Tax' => 'FY25 £53,500 | FY24 £35,500 | FY23 £18,400',
                'Profit after tax' => 'FY25 £160,500 | FY24 £112,500 | FY23 £78,600'])
            ->heading('Balance sheet (at 31 March)')
            ->facts(['Fixed assets' => 'FY25 £182,000 | FY24 £156,000', 'Current assets' => 'FY25 £941,000 | FY24 £784,000',
                'Creditors due within one year' => 'FY25 £435,000 | FY24 £412,000', 'Net assets' => 'FY25 £688,000 | FY24 £528,000',
                'Share capital and reserves' => 'FY25 £688,000 | FY24 £528,000'])
            ->para('The FY23 and FY24 figures are taken from the audited financial statements for those years, which were also audited by Hartley & Co. and are filed at Companies House.')
            ->heading('Independent auditor’s report to the members of Bluewave Networks Ltd')
            ->para('We have audited the financial statements of Bluewave Networks Ltd for the year ended 31 March 2025. In our opinion the financial statements give a true and fair view of the state of the company’s affairs as at 31 March 2025 and of its profit for the year then ended, and have been properly prepared in accordance with United Kingdom Generally Accepted Accounting Practice and the Companies Act 2006.')
            ->para('James Hartley FCA (Senior Statutory Auditor), for and on behalf of Hartley & Co., Chartered Accountants and Statutory Auditor, Sheffield. 20 June 2025.')
            ->para('Approved by the board on 18 June 2025 and signed on its behalf by Michael Hart, Director.'),
            ['issuer' => 'Hartley & Co. (ICAEW)', 'issued_at' => '2025-06-20', 'expires_at' => null]);

        $add('Bank reference letter', 'Barclays Bank Reference.pdf', (new SimplePdf)
            ->title('Barclays Bank UK PLC: Banker’s reference')
            ->facts(['Date' => '20 November 2026', 'Customer' => 'Bluewave Networks Ltd', 'Customer since' => 'April 2013'])
            ->para('To whom it may concern. Bluewave Networks Ltd has banked with us since April 2013. The account has been conducted satisfactorily and we consider the company good for normal business engagements. This reference is given in confidence and without responsibility on the part of the bank.')
            ->para('Signed: Andrew Clarke, Relationship Director, Barclays Business Banking, Sheffield.'),
            ['issuer' => 'Barclays', 'issued_at' => '2026-11-20', 'expires_at' => '2027-02-20', 'summary' => 'Bank reference dated 20 Nov 2026. Most buyers accept references up to 3 months old.']);

        $add('Case study — Riverside NHS Foundation Trust', 'Case Study - Riverside NHS.pdf', (new SimplePdf)
            ->title('Bluewave Networks Ltd case study: Riverside NHS Foundation Trust')
            ->facts(['Supplier' => 'Bluewave Networks Ltd', 'Client' => 'Riverside NHS Foundation Trust (public sector)', 'Contract' => 'LAN and Wi-Fi refresh across two hospital sites',
                'Value' => '£1,400,000', 'Delivered' => 'September 2023 to August 2024', 'Size' => '1,400 network ports and 520 Wi-Fi access points'])
            ->heading('What we did')
            ->para('Replaced end-of-life switching and Wi-Fi across both hospital sites in four phases, working nights and weekends on wards so clinical services were never interrupted. We built separate clinical, staff and patient networks, and handed over full documentation.')
            ->heading('Results')
            ->bullets(['Completed on time and 3% under budget.', 'Zero unplanned clinical downtime during the work.', 'Wi-Fi complaints from staff fell by 85% in the first six months.'])
            ->para('Client reference: Priya Shah, Head of Digital Infrastructure, Riverside NHS Foundation Trust. priya.shah@riverside-nhs.example, 0114 496 0123. “Bluewave delivered a complex refresh across live clinical areas without a single unplanned outage.”'),
            ['issued_at' => '2024-09-01']);

        $add('Case study — Eastbrook District Council', 'Case Study - Eastbrook DC.pdf', (new SimplePdf)
            ->title('Bluewave Networks Ltd case study: Eastbrook District Council')
            ->facts(['Supplier' => 'Bluewave Networks Ltd', 'Client' => 'Eastbrook District Council (public sector)', 'Contract' => 'Wide area network and Wi-Fi across 9 council sites, with 3 years of support',
                'Value' => '£900,000', 'Delivered' => 'April 2022 to February 2023'])
            ->heading('What we did')
            ->para('Designed and installed a new wide area network linking the council offices, 4 libraries and 4 depots, with public Wi-Fi and content filtering in the libraries. Library work was done outside opening hours. We now run the managed service with 24/7 monitoring and a 4-hour fix for priority 1 faults.')
            ->heading('Results')
            ->bullets(['99.97% network availability in 2025.', 'All priority 1 faults fixed within 4 hours.', 'Public Wi-Fi sessions in libraries up 40%.'])
            ->para('Client reference: Tom Bell, ICT Manager, Eastbrook District Council. tom.bell@eastbrook.example, 0113 496 0456. Project signed off by the Council on 28 February 2023.'),
            ['issued_at' => '2023-03-01']);

        $add('CV — Daniel Okoro', 'CV - Daniel Okoro.pdf', (new SimplePdf)
            ->title('Daniel Okoro: Lead Network Engineer, Bluewave Networks')
            ->facts(['Experience' => '14 years in enterprise networking', 'Qualifications' => 'Cisco CCIE Enterprise Infrastructure #61840; CompTIA Security+',
                'Clearance' => 'Security Check (SC) and enhanced DBS check (2026)'])
            ->para('Technical lead on the Riverside NHS and Eastbrook District Council programmes. Designs core and Wi-Fi networks and leads the out-of-hours installation teams.')
            ->heading('Employment')
            ->bullets(['2016 to now: Lead Network Engineer, Bluewave Networks Ltd, Sheffield.', '2012 to 2016: Network Engineer, Northern Health Informatics Service, Leeds.',
                '2011 to 2012: Graduate Network Technician, Sheffield City Council.'])
            ->heading('Education and certifications')
            ->bullets(['BEng (Hons) Electronic Engineering, University of Sheffield, 2011.', 'Cisco CCIE Enterprise Infrastructure, 2018 (#61840).', 'CompTIA Security+, 2021.']),
            ['issued_at' => '2026-02-01']);

        $add('CV — Sarah Whitfield', 'CV - Sarah Whitfield.pdf', (new SimplePdf)
            ->title('Sarah Whitfield: Project Manager, Bluewave Networks')
            ->facts(['Experience' => '9 years managing public sector ICT projects', 'Qualifications' => 'PRINCE2 Practitioner; APM Project Management Qualification',
                'Clearance' => 'Enhanced DBS check (2026)'])
            ->para('Project manager for the Riverside NHS Foundation Trust refresh, delivered on time and under budget. Runs phasing, stakeholder communication and change control with clients.')
            ->heading('Employment')
            ->bullets(['2019 to now: Project Manager, Bluewave Networks Ltd, Sheffield.', '2017 to 2019: ICT Project Officer, Rotherham Metropolitan Borough Council.'])
            ->heading('Education and certifications')
            ->bullets(['BSc (Hons) Business Information Systems, Sheffield Hallam University, 2016.', 'PRINCE2 Practitioner, 2018.', 'APM Project Management Qualification, 2020.']),
            ['issued_at' => '2026-02-01']);

        $add('Social value policy', 'Social Value Policy.pdf', (new SimplePdf)
            ->title('Bluewave Networks Ltd: Social value policy')
            ->facts(['Approved by' => 'Michael Hart, Managing Director', 'Approved' => '10 January 2026', 'Next review' => '10 January 2027'])
            ->bullets(['We take on at least 2 apprentices a year from our local area.', '78% of our supplier spend in FY25 was with Yorkshire-based businesses.',
                'We are an accredited Real Living Wage employer and pay all staff and subcontractors at least the Real Living Wage.'])
            ->para('Signed: Michael Hart, Managing Director, 10 January 2026.'),
            ['issued_at' => '2026-01-10', 'expires_at' => '2027-01-10']);

        // The health and safety policy is a Word document.
        $docs[] = ['title' => 'Health and safety policy', 'file' => 'Health and Safety Policy.docx', 'ext' => 'docx',
            'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'bytes' => self::docx([
                'Bluewave Networks Ltd: Health and safety policy statement',
                'This policy applies to all Bluewave Networks staff and subcontractors, including work on client sites.',
                'We will provide safe working conditions, risk assessments and method statements for every installation, training for all engineers, and suitable equipment for working at height and in public buildings.',
                'Engineers working in buildings open to the public, including libraries and children’s centres, follow our safeguarding procedure and hold an enhanced DBS check.',
                'Signed: Michael Hart, Managing Director. Date: 1 May 2026. This policy is reviewed every year; next review 1 May 2027.',
            ]),
            'fields' => ['issued_at' => '2026-05-01', 'expires_at' => '2027-05-01']];

        return $docs;
    }

    /** Upload live during the demo: turns "ISO 14001: Not met" into Met. */
    private static function iso14001(): SimplePdf
    {
        return (new SimplePdf)
            ->title('Certificate of Registration: ISO 14001:2015')
            ->para('This is to certify that BLUEWAVE NETWORKS LTD, Kelham Island, Sheffield, operates an Environmental Management System which complies with the requirements of ISO 14001:2015 for the following scope:')
            ->para('The design, installation and support of network infrastructure, including the reuse and recycling of replaced equipment.')
            ->facts(['Certificate number' => 'EMS 780114', 'Effective date' => '1 December 2026', 'Expiry date' => '30 November 2029',
                'Issued by' => 'BSI Assurance UK Ltd (UKAS accredited, UKAS management systems 003)'])
            ->para('Signed: Helen Price, Managing Director, Assurance, for and on behalf of BSI.');
    }

    /** Upload live as "Public liability insurance": AI should catch another company's, expired certificate. */
    private static function wrongInsurance(): SimplePdf
    {
        return (new SimplePdf)
            ->title('Certificate of insurance: Public liability')
            ->facts(['Insured' => 'Northgate Cabling Ltd', 'Address' => 'Unit 4, Riverside Park, Leeds', 'Insurer' => 'Aviva Insurance Ltd',
                'Policy number' => 'AV-PL-3381920', 'Period of insurance' => '1 July 2024 to 30 June 2025 (both days inclusive)',
                'Limit of indemnity' => '£2,000,000 any one occurrence'])
            ->para('We confirm that the above policy is in force for the period shown, subject to its terms, conditions and exclusions.');
    }

    /** @param list<string> $paragraphs */
    private static function docx(array $paragraphs): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $body = implode('', array_map(fn (string $p) => '<w:p><w:r><w:t xml:space="preserve">'.htmlspecialchars($p, ENT_XML1).'</w:t></w:r></w:p>', $paragraphs));
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    private static function script(): string
    {
        return <<<'TXT'
            PROCURPILOT DEMO SCRIPT (about 15 minutes)
            ===========================================
            Everything here is made up: Bluewave Networks Ltd and Northbridge Borough Council are fictional.

            BEFORE THE DEMO
            - Start MySQL and the app (composer run dev). Open http://localhost:8000.
            - Sign in as emma@bluewave.example / password (Bluewave Networks Ltd, the demo company).
            - Check the internet works: AI needs it.

            1. THE EVIDENCE VAULT (2 min)
               Open "Evidence vault". Every document was read by AI: open one (e.g. Public liability insurance)
               and show "Read by AI", the cover, dates and checks.
               LIVE CATCH: click Upload, choose "3 Upload live during the demo/Public Liability Certificate.pdf",
               title it "Public liability insurance (new)". AI reads it and warns: it is for Northgate Cabling Ltd,
               not Bluewave, it expired on 30 June 2025, and the cover is only £2m.
               Point: "It doesn't trust what people type. It reads the document." Then delete that upload.

            2. UPLOAD A TENDER (3 min)
               Tenders > New tender. Title "Corporate network refresh and managed Wi-Fi", buyer
               "Northbridge Borough Council", reference NBC/ICT/2027/014, deadline 15 January 2027 12:00.
               Upload the 3 PDFs in "1 Tender pack - Northbridge Council".
               AI reads them in 1-3 minutes (talk through the pack meanwhile).

            3. REQUIREMENTS (2 min)
               Open Requirements. Show "Read by AI · X% sure", the quote and page for each, "How bids are scored"
               (quality 60%, price 30%, social value 10%) and the submission rules (including "declare your use of AI").
               Confirm the requirements (people stay in control).

            4. ELIGIBILITY (3 min)
               Click "Check eligibility". Expect:
               - Met, with proof: turnover, the three insurances, Cyber Essentials Plus, ISO 27001,
                 two similar public sector contracts, health and safety policy.
               - Not met: ISO 14001 (no certificate in the vault) - a gap with a fix.
               - Promises for you to make: Real Living Wage, enhanced DBS checks.
               Open a Met result: show the proof document and the AI's reason.
               LIVE FIX: upload "3 Upload live during the demo/ISO 14001 Certificate.pdf" to the vault
               (category Certificates, title "ISO 14001"), then "Check eligibility" again: ISO 14001 turns Met.

            5. DECISION AND BID (4 min)
               Go to Decision, choose Proceed. Open the Bid step, pick "Implementation plan" or "Team and experience",
               click "Draft with AI". In under a minute: a draft that cites the real case studies and CVs,
               [TO ADD: ...] where there is no evidence, and the Checks panel listing what's missing and the
               reminder to declare AI use. Edit a sentence: people stay in charge; every version is kept.

            KEY MESSAGES
            - AI never invents: "Met" needs a real document, drafts only claim what the evidence shows.
            - Everything can be checked: quotes, page numbers, proof documents, audit log.
            - Cost: a whole tender (reading, eligibility, drafts) is well under $2 of AI.
            TXT;
    }
}
