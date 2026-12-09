/**
 * ProcurPilot domain types.
 *
 * These mirror the shape the Laravel API/Inertia props will eventually send.
 * Dates are ISO-8601 strings; money is minor-unit free (whole currency units).
 */

/* ------------------------------------------------------------------ */
/* Shared primitives                                                   */
/* ------------------------------------------------------------------ */

export type ISODate = string;

export interface Money {
    amount: number;
    currency: 'GBP' | 'EUR' | 'USD';
}

/** The ten workflow stages from the ProcurPilot spec. */
export type TenderStage =
    | 'intake' // 1. upload / import
    | 'extraction' // 2. parse documents & metadata
    | 'requirements' // 3. extract requirements
    | 'eligibility' // 4. assess against company profile
    | 'gaps' // 5. gap analysis
    | 'decision' // 6. go / no-go gate
    | 'compliance' // 7. compliance matrix
    | 'drafting' // 8. bid drafting
    | 'validation' // 9. validation & readiness
    | 'submitted'; // 10. sign-off & submission

/* ------------------------------------------------------------------ */
/* Tender (stages 1–2)                                                 */
/* ------------------------------------------------------------------ */

export type TenderDocumentKind = 'pdf' | 'docx' | 'zip' | 'xlsx';

/** How reading a document's text went (ING-02). */
export type ExtractionStatus = 'pending' | 'done' | 'partial' | 'failed';

export interface TenderDocument {
    id: string;
    name: string;
    kind: TenderDocumentKind;
    sizeBytes: number;
    pages?: number;
    /** e.g. "Invitation to tender", "Specification", "Pricing schedule" */
    role: string;
    uploadedAt: ISODate;
    /** Name of the uploaded ZIP this file came out of */
    fromArchive?: string;
    /** Real uploads only (the sample tenders have none) */
    extraction?: {
        status: ExtractionStatus;
        /** 1-based pages with no readable text, usually scans */
        unreadablePages?: number[];
        error?: string;
    };
    /** What Claude read in it (docs/ai-plan.md, jobs 1 and 2) */
    ai?: DocumentAiReading;
}

export interface DocumentAiReading {
    /** AI couldn't read it, so the keyword rules did */
    error?: string;
    /** The document seems to belong to another tender */
    mismatch?: { buyer: string | null; reference: string | null; reason: string | null };
    /** How bids are scored, e.g. Quality 70% */
    scoring?: { criterion: string; weight: number | null; page: number }[];
    /** Portal, deadline, formats, limits */
    submissionRules?: { rule: string; page: number }[];
    costUsd?: number;
}

export interface Buyer {
    name: string;
    type: 'central' | 'local' | 'nhs' | 'education' | 'devolved' | 'private' | 'international';
    location: string;
}

export interface Tender {
    id: string;
    reference: string;
    title: string;
    summary: string;
    buyer: Buyer;
    source: { kind: 'upload' } | { kind: 'feed'; feed: string; url: string };
    /** The buyer's own portal, for tenders picked from the public feeds */
    portalUrl?: string | null;
    publishedAt: ISODate;
    clarificationDeadline?: ISODate;
    deadline: ISODate;
    estimatedValue: Money | null;
    sector: string;
    lots?: number;
    stage: TenderStage;
    documents: TenderDocument[];
    /** 0-100, filled after stage 4 */
    eligibilityScore?: number;
    owner: { name: string; initials: string };
    createdAt: ISODate;
    /** Bumped each time the pack changes (real uploads only) */
    version?: number;
    /** One of the built-in sample tenders that preview the later stages */
    isSample?: boolean;
}

/* ------------------------------------------------------------------ */
/* Requirements (stage 3)                                              */
/* ------------------------------------------------------------------ */

export type RequirementCategory = 'mandatory' | 'scored' | 'informational';

export type RequirementTopic =
    | 'legal'
    | 'financial'
    | 'technical'
    | 'experience'
    | 'certification'
    | 'insurance'
    | 'personnel'
    | 'social_value'
    | 'submission';

/** Where a piece of text lives inside the tender pack. */
export interface SourceLocation {
    documentId: string;
    documentName: string;
    page: number;
    section?: string;
}

export interface Requirement {
    id: string;
    tenderId: string;
    /** Human-readable code shown in the matrix, e.g. "M-04" */
    code: string;
    title: string;
    /** Normalised requirement statement */
    text: string;
    category: RequirementCategory;
    topic: RequirementTopic;
    /** Percentage weight for scored requirements */
    weight?: number;
    source: SourceLocation & { quote: string };
    /** How it is checked against the company; none means a judgement the user makes (real tenders) */
    check?: RequirementCheck;
    /** "found" in the tender text, typed by the user ("manual"), or read by AI (real tenders) */
    origin?: 'found' | 'manual' | 'ai';
    /** Read by AI: how sure (0–100) and why */
    ai?: { confidence: number; reason: string };
    /** Suggestions are unconfirmed until the user accepts them */
    confirmed?: boolean;
    version?: number;
    /** Read from the tender: its words and where they are can't be edited */
    sourceLocked?: boolean;
    /** A person changed how it was read: who, why, and how it read before */
    humanEdit?: {
        by: string;
        at: ISODate;
        reason: string;
        was: { title: string; category: RequirementCategory; check: RequirementCheck | null } | null;
    };
    /** A change that makes it easier to pass, waiting for an owner */
    pending?: {
        remove: boolean;
        category: RequirementCategory | null;
        check: RequirementCheck | { type: 'judgement' } | null;
        reason: string;
        by: string;
        at: ISODate;
    };
}

/** ELG-01: the rule that checks a hard criterion. */
export type RequirementCheck =
    | { type: 'turnover_min'; amount: number; years?: number }
    | { type: 'insurance_min'; kind: 'public' | 'employers' | 'professional'; amount: number }
    | { type: 'certification'; name: string }
    | { type: 'years_trading'; years: number }
    | { type: 'vault_documents'; category: VaultCategory; count?: number };

/* ------------------------------------------------------------------ */
/* Company profile facts (the "evidence" side)                         */
/* ------------------------------------------------------------------ */

export type ProfileFactSource = 'company_profile' | 'certificate' | 'financial_statement' | 'case_study' | 'cv' | 'policy';

export interface ProfileFact {
    id: string;
    label: string;
    value: string;
    source: ProfileFactSource;
    documentName?: string;
    verifiedAt?: ISODate;
    expiresAt?: ISODate;
}

/* ------------------------------------------------------------------ */
/* Assessment & evidence (stage 4)                                     */
/* ------------------------------------------------------------------ */

export type AssessmentStatus = 'met' | 'partially_met' | 'not_met' | 'unknown';

export interface Evidence {
    id: string;
    requirementId: string;
    /** Exact words from the tender that the decision rests on */
    clauseQuote: string;
    /** Span inside clauseQuote to highlight (the decisive phrase) */
    highlight?: string;
    source: SourceLocation;
    profileFacts: ProfileFact[];
    /** Plain-language explanation of how the status was reached */
    reasoning: string;
}

export interface StatusOverride {
    previousStatus: AssessmentStatus;
    reason: string;
    by: string;
    at: ISODate;
    /** The vault document the person pointed to as proof */
    evidence?: EvidenceOption;
    /** AI checked whether that document supports it (job 5) */
    proofCheck?: { supports: 'yes' | 'partly' | 'no' | 'unclear'; reason: string; confidence: number };
}

export interface Assessment {
    id: string;
    requirementId: string;
    status: AssessmentStatus;
    /** 0-1 model confidence */
    confidence: number;
    summary: string;
    evidence: Evidence;
    assessedAt: ISODate;
    assessedBy: 'ebis-engine' | string;
    /** 'rule' for hard criteria, 'user' when there is no rule and the user decides, 'ai' for judgement calls (ELG-05) */
    method: 'rule' | 'ai' | 'user';
    /** EVD-02: evidence that expires before the tender deadline */
    stale?: { factLabel: string; expiresAt: ISODate };
    reviewed: boolean;
    override?: StatusOverride;
}

/* ------------------------------------------------------------------ */
/* Gap analysis & decision (stages 5–6)                                */
/* ------------------------------------------------------------------ */

export type GapSeverity = 'blocker' | 'fixable' | 'minor';

export interface Gap {
    id: string;
    requirementId: string;
    severity: GapSeverity;
    title: string;
    description: string;
    remedy: string;
    /** Estimated working days to close */
    timeToCloseDays: number;
    status: 'open' | 'in_progress' | 'closed';
    owner?: string;
    /** Rough out-of-pocket cost to close */
    cost?: Money;
    /**
     * The document that closes this gap, if any. "company" documents are reused
     * across tenders and saved to the vault; "bid" documents belong to this tender only.
     */
    evidence?: { scope: 'company' | 'bid'; title: string; category: VaultCategory };
}

export type DecisionOutcome = 'proceed' | 'decline';

export interface GoNoGoDecision {
    outcome: DecisionOutcome;
    reason: string;
    acknowledgedBlockers: string[];
    /** Conditions attached to a Go, e.g. "PCG signed by 12 Nov" */
    conditions?: string[];
    decidedBy: string;
    decidedAt: ISODate;
}

/* ------------------------------------------------------------------ */
/* Bid (stages 7–10)                                                   */
/* ------------------------------------------------------------------ */

export interface Citation {
    id: string;
    profileFactId: string;
    /** Character offset into the section body */
    anchor: number;
}

export interface ClaimWarning {
    id: string;
    excerpt: string;
    message: string;
    severity: 'error' | 'warning';
}

export interface BidSection {
    id: string;
    title: string;
    requirementIds: string[];
    body: string;
    wordLimit?: number;
    status: 'not_started' | 'drafting' | 'in_review' | 'complete';
    citations: Citation[];
    warnings: ClaimWarning[];
    assignee?: string;
}

export interface ReadinessIssue {
    id: string;
    sectionId?: string;
    requirementId?: string;
    priority: 'critical' | 'high' | 'medium' | 'low';
    message: string;
}

export interface Bid {
    id: string;
    tenderId: string;
    decision?: GoNoGoDecision;
    sections: BidSection[];
    /** 0-100 */
    readinessScore: number;
    issues: ReadinessIssue[];
    signedOff?: { by: string; at: ISODate };
}

/* ------------------------------------------------------------------ */
/* View models                                                         */
/* ------------------------------------------------------------------ */

/** A matrix row: a requirement joined with its assessment and any gap. */
export interface EligibilityRow {
    requirement: Requirement;
    assessment: Assessment;
    gap?: Gap;
}

/* ------------------------------------------------------------------ */
/* Evidence vault & company profile                                    */
/* ------------------------------------------------------------------ */

export type VaultCategory = 'company' | 'certificate' | 'insurance' | 'financial' | 'experience' | 'people' | 'policy' | 'other';

/** A vault document that can be attached as proof when a person sets a result. */
export interface EvidenceOption {
    id: string;
    title: string;
    category: VaultCategory;
}

/** A file in the company's evidence vault. Profile facts are read from it. */
export interface VaultDocument {
    id: string;
    title: string;
    category: VaultCategory;
    fileName: string;
    kind: TenderDocumentKind;
    sizeBytes: number;
    issuer?: string;
    reference?: string;
    issuedAt?: ISODate;
    expiresAt?: ISODate;
    /** Short summary of what the document proves */
    summary: string;
    /** ProfileFact ids extracted from this document */
    factIds: string[];
    uploadedAt: ISODate;
    uploadedBy: string;
    /** Set when this document replaced an older version */
    replaces?: string;
    /** What reading the document found, compared with what was entered (absent: uploaded before checks existed) */
    check?: DocumentCheck;
}

export interface DocumentCheck {
    /** passed: everything matched; warnings: something to look at; unreadable: no text (scan or photo) */
    status: 'passed' | 'warnings' | 'unreadable';
    notes: { level: 'ok' | 'warn'; text: string; wrong?: boolean }[];
    checkedAt?: ISODate;
    /** Claude read the document (job 3) */
    ai?: { confidence: number };
    /** AI found it is the wrong file: another kind of document, or another company's */
    wrong?: boolean;
    /** What AI found the file really is */
    foundInstead?: string;
}

/** The company as the Companies House register has it, from the last check. */
export interface CompaniesHouseCheck {
    found: boolean;
    checkedAt: ISODate;
    number: string;
    name?: string;
    status?: string;
    incorporatedOn?: string | null;
    address?: string;
    nameMatches?: boolean;
    dateMatches?: boolean;
    active?: boolean;
}

/** Something a tender asked for that isn't in the vault. */
export interface MissingEvidence {
    id: string;
    title: string;
    category: VaultCategory;
    factId?: string;
    why: string;
}

export interface CompanyProfile {
    legalName: string;
    tradingName: string;
    companyNumber: string;
    incorporatedAt: ISODate | null;
    registeredOffice: string;
    vatNumber: string;
    cdpId: string;
    website: string;
    sector: string;
    employees: number;
    engineers: number;
    turnover: { year: string; amount: number }[];
    auditor: string;
    insurance: { label: string; cover: number }[];
    socialValue: string[];
    about: string;
    /** Last check against the Companies House register */
    companiesHouse?: CompaniesHouseCheck | null;
}

/* ------------------------------------------------------------------ */
/* Documents checklist (BID-02 / VAL-02)                               */
/* ------------------------------------------------------------------ */

/**
 * form     — a buyer form ProcurPilot can pre-fill from the profile (BID-06)
 * company  — a standing document that comes from the evidence vault
 * bid      — a file that belongs to this tender only
 * response — the written answers, built in the bid editor
 */
export type ChecklistKind = 'form' | 'company' | 'bid' | 'response';

export interface ChecklistField {
    id: string;
    label: string;
    /** Value ProcurPilot pre-fills from the company profile */
    prefill?: string;
    /** Where the pre-fill came from, shown to the user */
    from?: string;
    hint?: string;
}

export interface ChecklistItem {
    id: string;
    kind: ChecklistKind;
    title: string;
    why: string;
    /** Where the tender pack asks for it, e.g. "ITT §7.3 · Form 1" */
    source: string;
    /** "conditional" items only apply in some cases, e.g. when using subcontractors */
    need: 'required' | 'conditional';
    condition?: string;
    /** Accepted file extensions */
    formats: string[];
    /** Stem used in the buyer's naming rule */
    fileStem: string;
    signature?: boolean;
    fields?: ChecklistField[];
    /** company items: matches a vault document title */
    vaultMatch?: string;
    missingId?: string;
}

/** What the user has done to a checklist item so far. */
export interface ChecklistProgress {
    fileName?: string;
    sizeBytes?: number;
    uploadedAt?: ISODate;
    uploadedBy?: string;
    fields?: Record<string, string>;
    notApplicable?: boolean;
}
