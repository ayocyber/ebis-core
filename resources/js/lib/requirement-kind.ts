import type { AssessmentStatus, Requirement } from '@/types/ebis';
import { FileText, Info, Lightbulb, type LucideIcon } from 'lucide-react';

/**
 * How a requirement is proved. Mirrors `Requirement::kind()` on the server.
 * - document: a rule checks it against the vault and company profile
 * - judgement: no rule; a person decides, backed by a case study, contract, reference or policy
 * - background: information only (e.g. the buyer's own duties), nothing to prove
 */
export type RequirementKind = 'document' | 'judgement' | 'background';

/** `method` covers sample tenders, whose rule-checked requirements carry no `check`. */
export function requirementKind(r: Pick<Requirement, 'category' | 'check'>, method?: 'rule' | 'ai' | 'user'): RequirementKind {
    if (r.category === 'informational') return 'background';
    return r.check || method === 'rule' ? 'document' : 'judgement';
}

export const kindMeta: Record<RequirementKind, { label: string; hint: string; icon: LucideIcon; className: string }> = {
    document: {
        label: 'Document',
        hint: 'Checked automatically against your Evidence vault and Company profile',
        icon: FileText,
        className: 'bg-sky-50 text-sky-700 ring-sky-600/20 dark:bg-sky-500/10 dark:text-sky-300 dark:ring-sky-400/20',
    },
    judgement: {
        label: 'Judgement',
        hint: 'No automatic check: a person decides, backed by a case study, contract, reference or policy',
        icon: Lightbulb,
        className: 'bg-violet-50 text-violet-700 ring-violet-600/20 dark:bg-violet-500/10 dark:text-violet-300 dark:ring-violet-400/20',
    },
    background: {
        label: 'Background',
        hint: 'Information only: nothing for you to prove',
        icon: Info,
        className: 'bg-slate-100 text-slate-600 ring-slate-500/20 dark:bg-slate-500/10 dark:text-slate-300 dark:ring-slate-400/20',
    },
};

/** Setting Met or Partially met needs a vault document as proof, except for background lines. Mirrors `Requirement::needsEvidenceFor()`. */
export function needsEvidence(r: Pick<Requirement, 'category' | 'check'>, status: AssessmentStatus): boolean {
    return (status === 'met' || status === 'partially_met') && requirementKind(r) !== 'background';
}
