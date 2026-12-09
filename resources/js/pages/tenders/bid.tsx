import { StatusBadge } from '@/components/ebis/badges';
import { TenderHeader } from '@/components/ebis/tender-header';
import { TenderNotFound } from '@/components/ebis/tender-not-found';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { draftFor } from '@/data/mock-bid';
import { findTender } from '@/data/mock-ebis';
import { useDictation } from '@/hooks/use-dictation';
import { type SectionVersion, useTenderWorkspace } from '@/hooks/use-tender-workspace';
import AppLayout from '@/layouts/app-layout';
import { sectionStatusMeta } from '@/lib/compliance';
import { factSourceLabels } from '@/lib/ebis';
import { canEdit } from '@/lib/roles';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import type { BidSection, EligibilityRow, ProfileFact, Tender } from '@/types/ebis';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    ArrowRight,
    BookOpen,
    CheckCircle2,
    CircleX,
    FileCheck2,
    FileText,
    History,
    ListChecks,
    Loader2,
    Mic,
    PanelLeftClose,
    PanelLeftOpen,
    Plus,
    Quote,
    RotateCcw,
    Save,
    ShieldCheck,
    Sparkles,
    Square,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';

type Panel = 'requirements' | 'evidence' | 'checks' | 'history';

const countWords = (t: string) => (t.trim() ? t.trim().split(/\s+/).length : 0);
const countCitations = (t: string) => (t.match(/\[[^\]]+\]/g) ?? []).length;

/** What the bid screen reads and changes. Sample tenders use the in-memory workspace; real ones the server. */
export interface BidWorkspaceApi {
    rows: EligibilityRow[];
    sections: BidSection[];
    versions: Record<string, SectionVersion[]>;
    updateSection: (sectionId: string, patch: Partial<Pick<BidSection, 'body' | 'status' | 'assignee'>>) => void;
    saveVersion: (sectionId: string, label: string, by?: string) => void;
    restoreVersion: (sectionId: string, versionId: string, by?: string) => void;
}

/** Sample tenders: everything stays in memory, and "Draft with ProcurPilot" plays a canned draft. */
export default function TenderBid({ tenderId }: { tenderId: string }) {
    const tender = findTender(tenderId);
    const workspace = useTenderWorkspace(tenderId);

    if (!tender) return <TenderNotFound />;

    return <BidScreen tender={tender} workspace={workspace} draftFor={draftFor} />;
}

/** Stage 8 (BID-03/05): write each section with citations, checks and version history. */
export function BidScreen({
    tender,
    workspace,
    draftFor,
    draftWithAi,
    onAddSection,
}: {
    tender: Tender;
    workspace: BidWorkspaceApi;
    /** Sample tenders: plays a canned draft */
    draftFor?: (section: BidSection) => string;
    /** Real tenders: Claude drafts on the server (job 6). Resolves to an error message, or null. Without either, drafting is "coming soon". */
    draftWithAi?: (sectionId: string, notes?: string) => Promise<string | null>;
    onAddSection?: (title: string) => void;
}) {
    const { role, auth } = usePage<SharedData>().props;
    const { rows, sections, versions, updateSection, saveVersion, restoreVersion } = workspace;
    const editable = canEdit(role);
    const [newSection, setNewSection] = useState('');

    const [selectedId, setSelectedId] = useState(() => sections.find((s) => s.warnings.length)?.id ?? sections[0]?.id);
    const [panel, setPanel] = useState<Panel>('checks');
    const [drafting, setDrafting] = useState(false);
    const [aiBusy, setAiBusy] = useState(false);
    const [aiError, setAiError] = useState<string | null>(null);
    const textRef = useRef<HTMLTextAreaElement>(null);
    const timer = useRef<number | null>(null);

    const section = sections.find((s) => s.id === selectedId) ?? sections[0];

    // The section list can be closed for more writing room; remembered on this device.
    const [listOpen, setListOpen] = useState(() => typeof window === 'undefined' || localStorage.getItem('bid.sections') !== 'closed');
    const toggleList = (open: boolean) => {
        setListOpen(open);
        localStorage.setItem('bid.sections', open ? 'open' : 'closed');
    };

    // Voice typing: each finished phrase goes in where the cursor is (or at the end).
    const voice = useDictation((text) => {
        if (!section || !text) return;
        const el = textRef.current;
        const body = section.body;
        const at = el && document.activeElement === el ? el.selectionStart : body.length;
        const before = body.slice(0, at);
        const after = body.slice(at);
        const phrase = text.charAt(0).toUpperCase() + text.slice(1);
        const glue = before === '' || /\s$/.test(before) || /^[.,!?:;\n]/.test(text) ? '' : ' ';
        const next =
            before + glue + (/[.!?]\s*$/.test(before) || before.trim() === '' ? phrase : text) + (after && !/^\s/.test(after) ? ' ' : '') + after;
        updateSection(section.id, { body: next, ...(section.status === 'not_started' ? { status: 'drafting' as const } : {}) });
        requestAnimationFrame(() => {
            if (el && document.activeElement === el) {
                const pos = next.length - after.length;
                el.setSelectionRange(pos, pos);
            }
        });
    });
    useEffect(() => () => voice.stop(), [selectedId]); // eslint-disable-line react-hooks/exhaustive-deps

    // Before drafting, ProcurPilot asks for the team's ideas (typed or spoken). Kept per section for a redraft.
    const [asking, setAsking] = useState(false);
    const [notes, setNotes] = useState<Record<string, string>>({});
    const notesVoice = useDictation((text) => {
        if (!section || !text) return;
        setNotes((all) => {
            const now = all[section.id] ?? '';
            return { ...all, [section.id]: now + (now === '' || /\s$/.test(now) ? '' : ' ') + text };
        });
    });
    const reqs = useMemo(() => rows.filter((r) => section?.requirementIds.includes(r.requirement.id)), [rows, section]);
    const facts = useMemo(() => {
        const map = new Map<string, ProfileFact>();
        reqs.forEach((r) => r.assessment.evidence.profileFacts.forEach((f) => map.set(f.id, f)));
        return [...map.values()];
    }, [reqs]);

    // Stop any running draft when switching sections or leaving.
    useEffect(() => () => stopDrafting(), [selectedId]);

    // Grow the textarea with its content.
    useEffect(() => {
        const el = textRef.current;
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = `${Math.max(el.scrollHeight, 360)}px`;
    }, [section?.body, selectedId]);

    if (!section) {
        return (
            <AppLayout breadcrumbs={[{ title: 'Tenders', href: '/tenders' }]}>
                <Head title={`Bid · ${tender.reference || tender.title}`} />
                <div className="flex w-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:px-8">
                    <TenderHeader tender={tender} viewing="drafting" />
                    <div className="bg-card flex flex-col items-center gap-3 rounded-2xl border p-10 text-center">
                        <FileText className="text-muted-foreground size-8" />
                        <p className="font-medium">No sections yet</p>
                        <p className="text-muted-foreground max-w-md text-sm">
                            Sections are made from the mandatory and scored requirements. Add one to start writing.
                        </p>
                        {onAddSection && editable && (
                            <form
                                className="flex w-full max-w-sm gap-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    if (newSection.trim()) onAddSection(newSection.trim());
                                }}
                            >
                                <Input
                                    value={newSection}
                                    onChange={(e) => setNewSection(e.target.value)}
                                    placeholder="Section title"
                                    aria-label="Section title"
                                />
                                <Button type="submit" disabled={!newSection.trim()}>
                                    <Plus className="size-4" /> Add
                                </Button>
                            </form>
                        )}
                    </div>
                </div>
            </AppLayout>
        );
    }

    function stopDrafting() {
        if (timer.current) window.clearInterval(timer.current);
        timer.current = null;
        setDrafting(false);
    }

    const draftWithEbis = () => {
        if (!draftFor) return;
        const words = draftFor(section).split(' ');
        const start = section.body.trim() ? `${section.body.trim()}\n\n` : '';
        let i = 0;
        setDrafting(true);
        if (section.status === 'not_started') updateSection(section.id, { status: 'drafting' });
        timer.current = window.setInterval(() => {
            i += 2;
            updateSection(section.id, { body: start + words.slice(0, i).join(' ') });
            if (i >= words.length) {
                stopDrafting();
                saveVersion(section.id, 'Drafted by ProcurPilot', 'ProcurPilot');
            }
        }, 30);
    };

    const runAiDraft = (withNotes?: string) => {
        if (!draftWithAi || aiBusy) return;
        setAsking(false);
        notesVoice.stop();
        setAiBusy(true);
        setAiError(null);
        void draftWithAi(section.id, withNotes).then((error) => {
            setAiBusy(false);
            setAiError(error);
            if (!error) setPanel('checks');
        });
    };

    const insertCitation = (fact: ProfileFact) => {
        const el = textRef.current;
        const token = ` [${fact.label}]`;
        const at = el ? el.selectionEnd : section.body.length;
        const body = section.body.slice(0, at) + token + section.body.slice(at);
        updateSection(section.id, { body });
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(at + token.length, at + token.length);
        });
    };

    const jumpTo = (excerpt: string) => {
        const el = textRef.current;
        const at = section.body.indexOf(excerpt);
        if (!el || at < 0) return;
        el.focus();
        el.setSelectionRange(at, at + excerpt.length);
    };

    const sectionVersions = versions[section.id] ?? [];
    const words = countWords(section.body);
    const over = section.wordLimit ? words > section.wordLimit : false;
    const done = sections.filter((s) => s.status === 'complete').length;
    const errors = section.warnings.filter((w) => w.severity === 'error').length;

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Tenders', href: '/tenders' },
                { title: tender.reference || tender.title, href: `/tenders/${tender.id}/eligibility` },
                { title: 'Bid', href: `/tenders/${tender.id}/bid` },
            ]}
        >
            <Head title={`Bid · ${tender.reference || tender.title}`} />

            <div className="flex w-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:px-8">
                <TenderHeader
                    tender={tender}
                    viewing="drafting"
                    actions={
                        <>
                            <Button variant="outline" size="sm" asChild>
                                <Link href={route('tenders.compliance', tender.id)}>
                                    <ArrowLeft className="size-4" /> Compliance
                                </Link>
                            </Button>
                            <Button variant="outline" size="sm" asChild>
                                <Link href={route('tenders.documents', tender.id)}>
                                    <FileCheck2 className="size-4" /> Documents
                                </Link>
                            </Button>
                            <Button size="sm" asChild>
                                <Link href={route('tenders.validation', tender.id)}>
                                    Check readiness <ArrowRight className="size-4" />
                                </Link>
                            </Button>
                        </>
                    }
                />

                {/* Mobile section picker */}
                <div className="xl:hidden">
                    <Select value={section.id} onValueChange={setSelectedId}>
                        <SelectTrigger className="h-11 w-full" aria-label="Section">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {sections.map((s) => (
                                <SelectItem key={s.id} value={s.id}>
                                    {s.title}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>

                <div
                    className={cn(
                        'grid items-start gap-5',
                        listOpen ? 'xl:grid-cols-[260px_minmax(0,1fr)_340px]' : 'xl:grid-cols-[minmax(0,1fr)_340px]',
                    )}
                >
                    {/* Section list */}
                    <nav
                        aria-label="Bid sections"
                        className={cn('bg-card hidden overflow-hidden rounded-2xl border xl:sticky xl:top-20', listOpen && 'xl:block')}
                    >
                        <div className="border-b px-4 py-3">
                            <div className="flex items-center justify-between gap-2">
                                <p className="text-sm font-semibold">Sections</p>
                                <Button
                                    size="icon"
                                    variant="ghost"
                                    className="-mr-2 size-7"
                                    onClick={() => toggleList(false)}
                                    aria-label="Hide sections"
                                    title="Hide sections for more writing room"
                                >
                                    <PanelLeftClose className="size-4" />
                                </Button>
                            </div>
                            <p className="text-muted-foreground text-xs">
                                {done} of {sections.length} complete
                            </p>
                            <div className="bg-muted mt-2 h-1 overflow-hidden rounded-full">
                                <div
                                    className="bg-status-met h-full rounded-full transition-[width] duration-500"
                                    style={{ width: `${(done / sections.length) * 100}%` }}
                                />
                            </div>
                        </div>
                        <ol className="p-1.5">
                            {sections.map((s, i) => (
                                <SectionItem key={s.id} index={i + 1} section={s} active={s.id === section.id} onClick={() => setSelectedId(s.id)} />
                            ))}
                        </ol>
                        {onAddSection && editable && (
                            <form
                                className="flex gap-1.5 border-t p-2"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    if (!newSection.trim()) return;
                                    onAddSection(newSection.trim());
                                    setNewSection('');
                                }}
                            >
                                <Input
                                    value={newSection}
                                    onChange={(e) => setNewSection(e.target.value)}
                                    placeholder="New section"
                                    aria-label="New section title"
                                    className="h-8 text-xs"
                                />
                                <Button
                                    type="submit"
                                    size="icon"
                                    variant="ghost"
                                    className="size-8 shrink-0"
                                    disabled={!newSection.trim()}
                                    aria-label="Add section"
                                >
                                    <Plus className="size-4" />
                                </Button>
                            </form>
                        )}
                    </nav>

                    {/* Editor */}
                    <section className="bg-card overflow-hidden rounded-2xl border" aria-label="Editor">
                        <div className="flex flex-wrap items-start justify-between gap-3 border-b px-5 py-4">
                            <div className="flex min-w-0 items-start gap-2">
                                {!listOpen && (
                                    <Button
                                        size="icon"
                                        variant="outline"
                                        className="mt-0.5 hidden size-8 shrink-0 xl:inline-flex"
                                        onClick={() => toggleList(true)}
                                        aria-label="Show sections"
                                        title={`Show sections (${done} of ${sections.length} complete)`}
                                    >
                                        <PanelLeftOpen className="size-4" />
                                    </Button>
                                )}
                                <div className="min-w-0">
                                    <h2 className="text-lg font-semibold tracking-tight">{section.title}</h2>
                                    <p className="text-muted-foreground text-xs">
                                        Answers {reqs.map((r) => r.requirement.code).join(', ') || 'no requirements yet'} ·{' '}
                                        {section.assignee ?? 'Unassigned'}
                                    </p>
                                </div>
                            </div>
                            <Select
                                value={section.status}
                                onValueChange={(v) => {
                                    const next = v as BidSection['status'];
                                    saveVersion(section.id, `Marked ${sectionStatusMeta[next].label.toLowerCase()}`);
                                    updateSection(section.id, { status: next });
                                }}
                                disabled={!editable}
                            >
                                <SelectTrigger className="h-8 w-36 text-xs" aria-label="Section status">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {(Object.keys(sectionStatusMeta) as BidSection['status'][]).map((st) => (
                                        <SelectItem key={st} value={st}>
                                            {sectionStatusMeta[st].label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>

                        <div className="bg-muted/30 flex flex-wrap items-center justify-between gap-2 border-b px-3 py-2">
                            <div className="flex items-center gap-1">
                                {drafting ? (
                                    <Button size="sm" variant="ghost" onClick={stopDrafting}>
                                        <Loader2 className="size-4 animate-spin" /> Writing… stop
                                    </Button>
                                ) : draftFor ? (
                                    <Button size="sm" variant="ghost" onClick={draftWithEbis} disabled={!editable} className="text-primary">
                                        <Sparkles className="size-4" /> {section.body.trim() ? 'Continue with ProcurPilot' : 'Draft with ProcurPilot'}
                                    </Button>
                                ) : draftWithAi ? (
                                    <Button
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => setAsking(true)}
                                        disabled={!editable || aiBusy}
                                        className="text-primary"
                                        title="Claude writes a first draft from the requirements and your evidence. What's there now is kept as a version."
                                    >
                                        {aiBusy ? (
                                            <>
                                                <Loader2 className="size-4 animate-spin" /> ProcurPilot is writing… (up to a minute)
                                            </>
                                        ) : (
                                            <>
                                                <Sparkles className="size-4" />{' '}
                                                {section.body.trim() ? 'Redraft with ProcurPilot' : 'Draft with ProcurPilot'}
                                            </>
                                        )}
                                    </Button>
                                ) : (
                                    <Button size="sm" variant="ghost" disabled title="Drafting arrives once it is switched on for your company.">
                                        <Sparkles className="size-4" /> Drafting: coming soon
                                    </Button>
                                )}
                                {voice.supported && (
                                    <Button
                                        size="sm"
                                        variant={voice.listening ? 'destructive' : 'ghost'}
                                        onClick={() => (voice.listening ? voice.stop() : voice.start())}
                                        disabled={!editable || drafting || aiBusy}
                                        title="Speak and your words are typed in where the cursor is"
                                    >
                                        {voice.listening ? (
                                            <>
                                                <Square className="size-3.5 fill-current" /> Stop
                                            </>
                                        ) : (
                                            <>
                                                <Mic className="size-4" /> Dictate
                                            </>
                                        )}
                                    </Button>
                                )}
                                <Button size="sm" variant="ghost" onClick={() => setPanel('evidence')} className="hidden sm:inline-flex">
                                    <Quote className="size-4" /> Cite evidence
                                </Button>
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => {
                                        saveVersion(section.id, 'Saved by hand');
                                        setPanel('history');
                                    }}
                                    disabled={!editable || drafting || !section.body.trim()}
                                    className="hidden sm:inline-flex"
                                >
                                    <Save className="size-4" /> Save version
                                </Button>
                            </div>
                            <div className="flex items-center gap-3 pr-2 text-xs">
                                <span className="text-muted-foreground tabular-nums">{countCitations(section.body)} citations</span>
                                <span className={cn('tabular-nums', over ? 'text-status-not-met font-semibold' : 'text-muted-foreground')}>
                                    {words.toLocaleString()}
                                    {section.wordLimit ? ` / ${section.wordLimit.toLocaleString()}` : ''} words
                                </span>
                            </div>
                        </div>
                        {section.wordLimit && (
                            <div className="bg-muted h-0.5">
                                <div
                                    className={cn('h-full transition-[width] duration-300', over ? 'bg-status-not-met' : 'bg-primary')}
                                    style={{ width: `${Math.min(100, (words / section.wordLimit) * 100)}%` }}
                                />
                            </div>
                        )}

                        {(voice.listening || voice.error) && (
                            <p
                                role={voice.error ? 'alert' : 'status'}
                                className={cn(
                                    'flex items-center gap-2 border-b px-5 py-2 text-sm',
                                    voice.error
                                        ? 'text-status-not-met bg-status-not-met/5'
                                        : 'bg-red-50 text-red-900 dark:bg-red-500/10 dark:text-red-200',
                                )}
                            >
                                {voice.error ?? (
                                    <>
                                        <span className="size-2 shrink-0 animate-pulse rounded-full bg-red-500" />
                                        <span className="min-w-0 truncate">
                                            Listening…{' '}
                                            {voice.hearing ? (
                                                <i className="opacity-70">“{voice.hearing}”</i>
                                            ) : (
                                                'speak now. Say “full stop” or “comma” for punctuation.'
                                            )}
                                        </span>
                                    </>
                                )}
                            </p>
                        )}
                        {aiError && (
                            <p role="alert" className="text-status-not-met bg-status-not-met/5 border-b px-5 py-2 text-sm">
                                {aiError}
                            </p>
                        )}
                        {draftWithAi && section.body.includes('[TO ADD') && (
                            <p className="text-status-partial border-b bg-amber-50 px-5 py-2 text-xs dark:bg-amber-500/10">
                                ProcurPilot only writes what your evidence shows. Fill in each [TO ADD: …] before submitting; see Checks for what’s
                                missing.
                            </p>
                        )}
                        <div className="relative">
                            <label htmlFor="section-body" className="sr-only">
                                {section.title}
                            </label>
                            <textarea
                                id="section-body"
                                ref={textRef}
                                value={section.body}
                                readOnly={!editable || drafting || aiBusy}
                                onBlur={() => editable && !drafting && !aiBusy && saveVersion(section.id, 'Edited')}
                                onChange={(e) => {
                                    updateSection(section.id, {
                                        body: e.target.value,
                                        ...(section.status === 'not_started' && e.target.value.trim() ? { status: 'drafting' as const } : {}),
                                    });
                                }}
                                placeholder={
                                    draftFor || draftWithAi
                                        ? 'Start writing, or let ProcurPilot draft this section from the tender clauses and your evidence.'
                                        : 'Start writing. Use Cite evidence to reference facts from your vault and profile.'
                                }
                                className="placeholder:text-muted-foreground/70 block min-h-[360px] w-full resize-none bg-transparent px-5 py-5 text-[15px] leading-7 outline-none sm:px-8 sm:py-7"
                            />
                            {!section.body.trim() && !drafting && editable && draftFor && (
                                <div className="pointer-events-none absolute inset-x-0 bottom-10 flex justify-center">
                                    <Button
                                        size="sm"
                                        onClick={draftWithEbis}
                                        className="pointer-events-auto rounded-full shadow-[0_10px_28px_-12px_var(--glow)]"
                                    >
                                        <Sparkles className="size-4" /> Draft this section with ProcurPilot
                                    </Button>
                                </div>
                            )}
                            {!section.body.trim() && !aiBusy && editable && draftWithAi && (
                                <div className="pointer-events-none absolute inset-x-0 bottom-10 flex justify-center">
                                    <Button
                                        size="sm"
                                        onClick={() => setAsking(true)}
                                        className="pointer-events-auto rounded-full shadow-[0_10px_28px_-12px_var(--glow)]"
                                    >
                                        <Sparkles className="size-4" /> Draft this section with ProcurPilot
                                    </Button>
                                </div>
                            )}
                        </div>
                    </section>

                    {/* Side panel */}
                    <aside className="bg-card overflow-hidden rounded-2xl border xl:sticky xl:top-20" aria-label="Section helpers">
                        <div role="tablist" className="grid grid-cols-4 border-b text-xs font-medium">
                            {(
                                [
                                    ['checks', 'Checks', ListChecks, section.warnings.length],
                                    ['requirements', 'Asks', FileText, reqs.length],
                                    ['evidence', 'Evidence', BookOpen, facts.length],
                                    ['history', 'History', History, sectionVersions.length],
                                ] as const
                            ).map(([p, label, Icon, n]) => (
                                <button
                                    key={p}
                                    role="tab"
                                    aria-selected={panel === p}
                                    onClick={() => setPanel(p)}
                                    className={cn(
                                        'flex items-center justify-center gap-1.5 border-b-2 py-3 transition-colors',
                                        panel === p
                                            ? 'border-primary text-foreground'
                                            : 'text-muted-foreground hover:text-foreground border-transparent',
                                    )}
                                >
                                    <Icon className="size-3.5" /> {label}
                                    <span
                                        className={cn(
                                            'rounded-full px-1.5 text-[10px] tabular-nums',
                                            p === 'checks' && n
                                                ? errors
                                                    ? 'bg-status-not-met/15 text-status-not-met'
                                                    : 'bg-status-partial/15 text-status-partial'
                                                : 'bg-muted',
                                        )}
                                    >
                                        {n}
                                    </span>
                                </button>
                            ))}
                        </div>

                        <div className="max-h-[70vh] overflow-y-auto p-4">
                            {panel === 'checks' &&
                                (section.warnings.length ? (
                                    <ul className="space-y-3">
                                        {section.warnings.map((w) => (
                                            <li
                                                key={w.id}
                                                className={cn(
                                                    'rounded-xl border p-3',
                                                    w.severity === 'error'
                                                        ? 'border-status-not-met/30 bg-status-not-met/5'
                                                        : 'border-status-partial/30 bg-status-partial/5',
                                                )}
                                            >
                                                <p className="flex items-center gap-1.5 text-xs font-semibold">
                                                    {w.severity === 'error' ? (
                                                        <CircleX className="text-status-not-met size-3.5" />
                                                    ) : (
                                                        <AlertTriangle className="text-status-partial size-3.5" />
                                                    )}
                                                    {w.severity === 'error' ? 'Unsupported claim' : 'Check this claim'}
                                                </p>
                                                <p className="mt-2 text-sm">“{w.excerpt}”</p>
                                                <p className="text-muted-foreground mt-1 text-xs leading-relaxed">{w.message}</p>
                                                <button
                                                    onClick={() => jumpTo(w.excerpt)}
                                                    className="text-primary mt-2 text-xs font-medium hover:underline"
                                                >
                                                    Show in text
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                ) : (
                                    <div className="flex flex-col items-center gap-2 py-8 text-center">
                                        <ShieldCheck className="text-status-met size-8" />
                                        <p className="text-sm font-medium">No claim problems</p>
                                        <p className="text-muted-foreground text-xs">Every claim ProcurPilot checked is backed by your evidence.</p>
                                    </div>
                                ))}

                            {panel === 'requirements' && (
                                <ul className="space-y-3">
                                    {reqs.map((r) => (
                                        <li key={r.requirement.id} className="rounded-xl border p-3">
                                            <div className="flex items-start justify-between gap-2">
                                                <p className="text-sm font-medium">
                                                    <span className="text-muted-foreground mr-1.5 font-mono text-xs">{r.requirement.code}</span>
                                                    {r.requirement.title}
                                                </p>
                                                <StatusBadge status={r.assessment.status} className="text-[10px]" />
                                            </div>
                                            <p className="border-primary/40 text-muted-foreground mt-2 border-l-2 pl-2.5 text-xs leading-relaxed">
                                                {r.requirement.source.quote}
                                            </p>
                                            <p className="text-muted-foreground mt-2 text-[11px]">
                                                p. {r.requirement.source.page} · {r.requirement.source.section}
                                                {r.requirement.weight ? ` · ${r.requirement.weight}% weight` : ''}
                                            </p>
                                        </li>
                                    ))}
                                    {!reqs.length && (
                                        <p className="text-muted-foreground py-6 text-center text-sm">Map requirements in the compliance matrix.</p>
                                    )}
                                </ul>
                            )}

                            {panel === 'history' && (
                                <VersionHistory
                                    versions={sectionVersions}
                                    current={section.body}
                                    editable={editable && !drafting}
                                    onRestore={(id) => restoreVersion(section.id, id, auth.user.name)}
                                />
                            )}

                            {panel === 'evidence' && (
                                <ul className="space-y-2">
                                    {facts.map((f) => (
                                        <li key={f.id} className="hover:border-primary/30 group rounded-xl border p-3 transition-colors">
                                            <div className="flex items-start justify-between gap-2">
                                                <div className="min-w-0">
                                                    <p className="text-muted-foreground text-[10px] font-semibold tracking-wide uppercase">
                                                        {factSourceLabels[f.source]}
                                                    </p>
                                                    <p className="text-sm font-medium">{f.label}</p>
                                                </div>
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    className="h-7 shrink-0 px-2 text-xs"
                                                    onClick={() => insertCitation(f)}
                                                    disabled={!editable || drafting}
                                                >
                                                    <Plus className="size-3.5" /> Cite
                                                </Button>
                                            </div>
                                            <p className="text-muted-foreground mt-1 text-xs leading-relaxed">{f.value}</p>
                                        </li>
                                    ))}
                                    {!facts.length && (
                                        <p className="text-muted-foreground py-6 text-center text-sm">No evidence linked to this section yet.</p>
                                    )}
                                </ul>
                            )}
                        </div>
                    </aside>
                </div>
            </div>
            <Dialog
                open={asking}
                onOpenChange={(o) => {
                    if (!o) notesVoice.stop();
                    setAsking(o);
                }}
            >
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Sparkles className="text-primary size-4" /> Anything to tell ProcurPilot first?
                        </DialogTitle>
                        <DialogDescription>
                            Optional. Your ideas for “{section.title}”: points to make, a contract to mention, facts about the team, the tone you
                            want. Type or speak. ProcurPilot uses them with your evidence and cites them as [Team notes].
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <textarea
                            value={notes[section.id] ?? ''}
                            onChange={(e) => setNotes((all) => ({ ...all, [section.id]: e.target.value }))}
                            rows={5}
                            maxLength={4000}
                            placeholder="e.g. Mention our 3-year repairs contract with Newport City Homes. We have 12 multi-trade operatives and a 24/7 call centre. Keep it plain and practical."
                            className="border-input bg-background placeholder:text-muted-foreground/70 focus-visible:ring-ring/40 w-full resize-none rounded-lg border px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-2"
                        />
                        {notesVoice.supported && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant={notesVoice.listening ? 'destructive' : 'outline'}
                                    onClick={() => (notesVoice.listening ? notesVoice.stop() : notesVoice.start())}
                                >
                                    {notesVoice.listening ? (
                                        <>
                                            <Square className="size-3.5 fill-current" /> Stop
                                        </>
                                    ) : (
                                        <>
                                            <Mic className="size-4" /> Speak your ideas
                                        </>
                                    )}
                                </Button>
                                {notesVoice.listening && (
                                    <span className="text-muted-foreground flex min-w-0 items-center gap-1.5 text-xs">
                                        <span className="size-2 shrink-0 animate-pulse rounded-full bg-red-500" />
                                        <span className="truncate">{notesVoice.hearing ? `“${notesVoice.hearing}”` : 'Listening…'}</span>
                                    </span>
                                )}
                            </div>
                        )}
                        {notesVoice.error && (
                            <p role="alert" className="text-status-not-met text-xs">
                                {notesVoice.error}
                            </p>
                        )}
                    </div>
                    <DialogFooter className="gap-2 sm:gap-0">
                        <Button variant="outline" onClick={() => runAiDraft()}>
                            Skip, just draft
                        </Button>
                        <Button onClick={() => runAiDraft(notes[section.id])} disabled={!(notes[section.id] ?? '').trim()}>
                            <Sparkles className="size-4" /> Draft with my ideas
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}

function VersionHistory({
    versions,
    current,
    editable,
    onRestore,
}: {
    versions: SectionVersion[];
    current: string;
    editable: boolean;
    onRestore: (id: string) => void;
}) {
    const [open, setOpen] = useState<string | null>(null);
    if (!versions.length)
        return (
            <p className="text-muted-foreground py-6 text-center text-sm">
                No saved versions yet. ProcurPilot keeps one every time you leave the editor, change the status or draft with ProcurPilot.
            </p>
        );
    return (
        <ol className="space-y-2">
            {versions.map((v, i) => {
                const isCurrent = v.body === current;
                const expanded = open === v.id;
                return (
                    <li key={v.id} className={cn('rounded-xl border p-3', isCurrent && 'border-primary/30 bg-primary/[0.03]')}>
                        <div className="flex items-start justify-between gap-2">
                            <div className="min-w-0">
                                <p className="text-sm font-medium">
                                    {v.label}
                                    {isCurrent && <span className="text-primary ml-1.5 text-[11px] font-semibold">Current</span>}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {v.by} ·{' '}
                                    {new Date(v.at).toLocaleString('en-GB', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })} ·{' '}
                                    {countWords(v.body).toLocaleString()} words
                                    {i === versions.length - 1 && ' · oldest'}
                                </p>
                            </div>
                            {!isCurrent && editable && (
                                <Button size="sm" variant="outline" className="h-7 shrink-0 px-2 text-xs" onClick={() => onRestore(v.id)}>
                                    <RotateCcw className="size-3.5" /> Restore
                                </Button>
                            )}
                        </div>
                        <button onClick={() => setOpen(expanded ? null : v.id)} className="text-primary mt-1.5 text-xs font-medium hover:underline">
                            {expanded ? 'Hide text' : 'Show text'}
                        </button>
                        {expanded && (
                            <p className="bg-muted/50 text-muted-foreground mt-2 max-h-48 overflow-y-auto rounded-lg p-2.5 text-xs leading-relaxed whitespace-pre-wrap">
                                {v.body}
                            </p>
                        )}
                    </li>
                );
            })}
        </ol>
    );
}

function SectionItem({ index, section, active, onClick }: { index: number; section: BidSection; active: boolean; onClick: () => void }) {
    const meta = sectionStatusMeta[section.status];
    const errors = section.warnings.filter((w) => w.severity === 'error').length;
    return (
        <li>
            <button
                onClick={onClick}
                aria-current={active ? 'true' : undefined}
                className={cn(
                    'flex w-full items-start gap-2.5 rounded-lg px-2.5 py-2 text-left transition-colors',
                    active ? 'bg-primary/8 dark:bg-primary/15' : 'hover:bg-muted/60',
                )}
            >
                <span
                    className={cn(
                        'mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-semibold tabular-nums',
                        section.status === 'complete' ? 'bg-status-met/15 text-status-met' : 'bg-muted text-muted-foreground',
                    )}
                >
                    {section.status === 'complete' ? <CheckCircle2 className="size-3.5" /> : index}
                </span>
                <span className="min-w-0 flex-1">
                    <span className={cn('block text-sm leading-snug', active && 'font-medium')}>{section.title}</span>
                    <span className="text-muted-foreground mt-0.5 flex items-center gap-1.5 text-[11px]">
                        <span className={cn('size-1.5 rounded-full', meta.dot)} /> {meta.label}
                        {section.warnings.length > 0 && (
                            <span
                                className={cn(
                                    'ml-auto flex items-center gap-0.5 font-medium',
                                    errors ? 'text-status-not-met' : 'text-status-partial',
                                )}
                            >
                                <AlertTriangle className="size-3" /> {section.warnings.length}
                            </span>
                        )}
                    </span>
                </span>
            </button>
        </li>
    );
}
