import { evidenceSlots, type EvidenceSlot } from '@/data/evidence-slots';

/** What the server could read from a file before it is saved (Claude when AI is on, else DocumentReader). */
export interface DocumentReading {
    readable: boolean;
    /** Evidence slot id the document reads like, e.g. "el" */
    kind: string | null;
    issuer: string | null;
    reference: string | null;
    expires_at: string | null;
    fact: string | null;
    /** AI only: when it was issued, the facts it proves, and how sure it was */
    issued_at?: string | null;
    summary?: string | null;
    confidence?: number;
    ai?: boolean;
    /** AI only: what the document really is ("other" when it is none of the evidence types) */
    read_as?: string;
    company_name?: string | null;
    /** AI only: set to the company named when it isn't this company's document */
    other_company?: string | null;
}

/** Sends the file to be read. Nothing is stored. Resolves null when reading fails, so the user just types the details. */
export async function readDocument(file: File): Promise<DocumentReading | null> {
    const body = new FormData();
    body.append('file', file);
    const token = decodeURIComponent(document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
    try {
        const res = await fetch('/vault/read', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
            body,
        });
        return res.ok ? ((await res.json()) as DocumentReading) : null;
    } catch {
        return null;
    }
}

export const slotFor = (kind: string | null | undefined): EvidenceSlot | undefined => (kind ? evidenceSlots.find((s) => s.id === kind) : undefined);

/** Which details were filled in from the document, for "Read from the document: …". */
export function foundFields(r: DocumentReading | null | undefined): string[] {
    if (!r) return [];
    return [r.issuer && 'issuer', r.reference && 'reference', r.issued_at && 'issue date', r.expires_at && 'expiry date', r.fact && 'cover'].filter(
        Boolean,
    ) as string[];
}

/** "Read by ProcurPilot · 90% sure: " in front of what was filled in, so people know to check it. */
export function readByLabel(r: DocumentReading | null | undefined): string {
    return r?.ai ? `Read by ProcurPilot · ${r.confidence ?? 0}% sure. ` : '';
}

/**
 * Before saving: AI found the file isn't what it's being added as, or is another company's.
 * `expected` is the evidence slot it's being added to, if any.
 */
export function readingWarning(r: DocumentReading | null | undefined, expected: EvidenceSlot | undefined): string | null {
    if (!r?.ai || !r.readable) return null;
    const what = r.summary ? ` ProcurPilot read it as: ${r.summary}` : '';
    if (expected && r.read_as && r.read_as !== expected.id) {
        const readAs = slotFor(r.read_as);
        return `This doesn’t look like ${expected.title.toLowerCase()}${readAs ? `; it reads like ${readAs.title.toLowerCase()}` : ''}. Is it the right file?${what}`;
    }
    if (r.other_company) return `This document is for ${r.other_company}, not your company. Is it the right file?${what}`;
    return null;
}
