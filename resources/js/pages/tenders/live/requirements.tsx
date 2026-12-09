import { CategoryBadge, KindBadge } from '@/components/ebis/badges';
import { TenderHeader } from '@/components/ebis/tender-header';
import { RequirementFormDialog } from '@/components/requirements/requirement-form-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { categoryMeta, topicLabels } from '@/lib/ebis';
import { sendJson } from '@/lib/http';
import { requirementKind } from '@/lib/requirement-kind';
import { describeCheck } from '@/lib/requirements';
import { canEdit, isOwner } from '@/lib/roles';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import type { Requirement, RequirementCategory, RequirementCheck, Tender, TenderDocument } from '@/types/ebis';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowLeft,
    BarChart3,
    Check,
    CheckCheck,
    ClipboardList,
    ExternalLink,
    FileSearch,
    FileText,
    ListChecks,
    Loader2,
    PackageOpen,
    Pencil,
    PencilLine,
    Plus,
    Scale,
    ShieldAlert,
    Sparkles,
    Trash2,
    Wand2,
    X,
} from 'lucide-react';
import { useState } from 'react';

const order: RequirementCategory[] = ['mandatory', 'scored', 'informational'];

/** "Help me choose": ProcurPilot's sorting of the suggestions, per suggestion id. */
type Triage = {
    lots: { key: string; name: string }[];
    recommended: { key: string; reason: string }[];
    /** Set when no lot suits the company: why */
    noFit: string | null;
    items: Record<string, { lot: string | null; duplicate_of: string | null; is_requirement: boolean; reason: string }>;
    at: string;
};

/** Mirrors RequirementTriage::decide on the server, so the page can show what Apply will do. */
function decide(t: Triage, lots: string[], ids: string[]): Record<string, 'confirm' | 'dismiss'> {
    const out: Record<string, 'confirm' | 'dismiss'> = {};
    for (const id of ids) {
        const i = t.items[id];
        if (!i) continue;
        out[id] = !i.is_requirement || (i.lot !== null && !lots.includes(i.lot)) ? 'dismiss' : 'confirm';
    }
    for (const id of ids) {
        const dup = t.items[id]?.duplicate_of;
        if (out[id] === 'confirm' && dup && out[dup] === 'confirm') out[id] = 'dismiss';
    }
    return out;
}

export default function LiveRequirements({
    tender,
    requirements,
    suggestions,
    triage: savedTriage,
    canTriage,
}: {
    tender: Tender;
    requirements: Requirement[];
    suggestions: Requirement[];
    triage: Triage | null;
    canTriage?: boolean;
}) {
    const { role } = usePage<SharedData>().props;
    const editable = canEdit(role);
    const owner = isOwner(role);
    const [removeReason, setRemoveReason] = useState('');
    // Taking away a mandatory requirement waits for an owner, with a reason.
    const removalNeedsApproval = (r: Requirement | null) => r !== null && r.category === 'mandatory' && !owner;
    const review = owner
        ? {
              onApprove: (r: Requirement) => post(route('tenders.requirements.approve', [tender.id, r.id])),
              onReject: (r: Requirement) => post(route('tenders.requirements.reject', [tender.id, r.id])),
          }
        : {};
    const [form, setForm] = useState<{ editing?: Requirement } | null>(null);
    const [removing, setRemoving] = useState<Requirement | null>(null);
    const [busy, setBusy] = useState(false);

    const post = (url: string) => router.post(url, {}, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const mandatory = requirements.filter((r) => r.category === 'mandatory').length;

    // Help me choose
    const [triage, setTriage] = useState<Triage | null>(savedTriage);
    const [lots, setLots] = useState<string[]>(() => savedTriage?.recommended.map((l) => l.key) ?? []);
    const [sorting, setSorting] = useState(false);
    const [sortError, setSortError] = useState<string | null>(null);
    const plan = triage
        ? decide(
              triage,
              lots,
              suggestions.map((s) => s.id),
          )
        : {};
    const runTriage = () => {
        setSorting(true);
        setSortError(null);
        sendJson<{ triage: Triage }>('POST', route('tenders.requirements.triage', tender.id))
            .then(({ triage: t }) => {
                setTriage(t);
                setLots(t.recommended.map((l) => l.key));
            })
            .catch((e: unknown) => setSortError(e instanceof Error ? e.message : 'ProcurPilot couldn’t sort them just now.'))
            .finally(() => setSorting(false));
    };
    const applyTriage = () =>
        router.post(
            route('tenders.requirements.apply-triage', tender.id),
            { lots },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );

    return (
        <AppLayout
            breadcrumbs={[
                { title: 'Tenders', href: '/tenders' },
                { title: tender.reference || tender.title, href: route('tenders.show', tender.id) },
                { title: 'Requirements', href: route('tenders.requirements', tender.id) },
            ]}
        >
            <Head title={`Requirements · ${tender.reference || tender.title}`} />

            <div className="flex w-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:px-8">
                <TenderHeader
                    tender={tender}
                    viewing="requirements"
                    actions={
                        <>
                            <Button variant="outline" size="sm" asChild>
                                <Link href={route('tenders.show', tender.id)}>
                                    <ArrowLeft className="size-4" /> Documents
                                </Link>
                            </Button>
                            {editable && (
                                <Button size="sm" onClick={() => setForm({})}>
                                    <Plus className="size-4" /> Add requirement
                                </Button>
                            )}
                        </>
                    }
                />

                {/* Picked from the public feeds and nothing added since: only the notice has been read. */}
                {tender.source.kind === 'feed' && tender.documents.length <= 1 && (
                    <section className="border-status-partial/40 bg-status-partial/5 animate-fade-up rounded-2xl border p-5">
                        <h2 className="flex items-center gap-2 font-semibold tracking-tight">
                            <PackageOpen className="text-status-partial size-4" /> Only the published notice has been read
                        </h2>
                        <p className="text-muted-foreground mt-1 max-w-3xl text-sm">
                            Buyers put the real requirements (turnover, insurance, certificates, method statements) in the tender pack, not in the
                            notice. Get the pack from the buyer’s portal (a free supplier login), then add it on the Documents page. ProcurPilot will
                            read it and suggest the requirements here.
                        </p>
                        <p className="text-muted-foreground mt-2 max-w-3xl text-sm">
                            <b className="text-foreground font-medium">Carrying on without it?</b> You can add requirements yourself with “Add
                            requirement”. The eligibility check and the bid will only cover what you add, so a missed pass/fail rule or scored
                            question lowers your chances.
                        </p>
                        <div className="mt-3 flex flex-wrap gap-2">
                            {tender.portalUrl && (
                                <Button size="sm" asChild>
                                    <a href={tender.portalUrl} target="_blank" rel="noreferrer">
                                        Open the buyer’s portal <ExternalLink className="size-3.5" />
                                    </a>
                                </Button>
                            )}
                            <Button size="sm" variant="outline" asChild>
                                <a href={tender.source.url} target="_blank" rel="noreferrer">
                                    View the notice <ExternalLink className="size-3.5" />
                                </a>
                            </Button>
                            <Button size="sm" variant="outline" asChild>
                                <Link href={route('tenders.show', tender.id)}>Add the tender pack</Link>
                            </Button>
                        </div>
                    </section>
                )}

                <AiFindings documents={tender.documents} />

                {editable && canTriage && suggestions.length > 1 && (
                    <HelpMeChoose
                        triage={triage}
                        lots={lots}
                        setLots={setLots}
                        plan={plan}
                        sorting={sorting}
                        error={sortError}
                        busy={busy}
                        onSort={runTriage}
                        onApply={applyTriage}
                    />
                )}

                {/* Suggestions found in the text */}
                {suggestions.length > 0 && (
                    <section
                        aria-labelledby="sugg-title"
                        className="bg-card animate-fade-up rounded-2xl border shadow-[0_20px_60px_-40px_var(--glow)] [animation-delay:60ms]"
                    >
                        <header className="flex flex-col gap-3 border-b px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                            <div>
                                <h2 id="sugg-title" className="flex items-center gap-2 font-semibold tracking-tight">
                                    <FileSearch className="text-primary size-4" /> Found in the documents ({suggestions.length})
                                </h2>
                                <p className="text-muted-foreground text-xs">
                                    Sentences that read like requirements. Check each one: confirm it, fix it, or dismiss it. Only confirmed
                                    requirements are checked.
                                </p>
                            </div>
                            {editable && suggestions.length > 1 && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    onClick={() => post(route('tenders.requirements.confirm', tender.id))}
                                >
                                    <CheckCheck className="size-4" /> Confirm all
                                </Button>
                            )}
                        </header>
                        <ul className="divide-y">
                            {suggestions.map((s) => (
                                <RequirementRow
                                    key={s.id}
                                    req={s}
                                    choice={triage?.items[s.id] ? { verdict: plan[s.id], reason: triage.items[s.id].reason } : undefined}
                                    {...review}
                                    actions={
                                        editable && (
                                            <>
                                                <Button
                                                    size="sm"
                                                    disabled={busy}
                                                    onClick={() => post(route('tenders.requirements.confirm', [tender.id, s.id]))}
                                                >
                                                    <Check className="size-4" /> Confirm
                                                </Button>
                                                <IconButton label="Edit" onClick={() => setForm({ editing: s })} icon={Pencil} />
                                                <IconButton
                                                    label="Dismiss"
                                                    onClick={() =>
                                                        removalNeedsApproval(s)
                                                            ? setRemoving(s)
                                                            : router.delete(route('tenders.requirements.destroy', [tender.id, s.id]), {
                                                                  preserveScroll: true,
                                                              })
                                                    }
                                                    icon={X}
                                                />
                                            </>
                                        )
                                    }
                                />
                            ))}
                        </ul>
                    </section>
                )}

                {/* Confirmed */}
                <section aria-labelledby="req-title" className="animate-fade-up space-y-4 [animation-delay:100ms]">
                    <div className="flex items-baseline justify-between gap-3">
                        <h2 id="req-title" className="flex items-center gap-2 text-base font-semibold">
                            <ListChecks className="text-primary size-4" /> Requirements
                            <span className="text-muted-foreground font-normal tabular-nums">({requirements.length})</span>
                        </h2>
                        {requirements.length > 0 && <p className="text-muted-foreground text-xs">{mandatory} mandatory</p>}
                    </div>

                    {requirements.length === 0 ? (
                        <div className="text-muted-foreground rounded-2xl border border-dashed p-10 text-center text-sm">
                            {suggestions.length
                                ? 'Confirm the suggestions above, or add requirements yourself.'
                                : 'No requirements yet. Add the ones in the tender, starting with the mandatory selection criteria.'}
                        </div>
                    ) : (
                        order
                            .filter((c) => requirements.some((r) => r.category === c))
                            .map((c) => (
                                <div key={c} className="space-y-2">
                                    <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{categoryMeta[c].label}</p>
                                    <ul className="bg-card divide-y overflow-hidden rounded-xl border shadow-xs">
                                        {requirements
                                            .filter((r) => r.category === c)
                                            .map((r) => (
                                                <RequirementRow
                                                    key={r.id}
                                                    req={r}
                                                    {...review}
                                                    actions={
                                                        editable && (
                                                            <>
                                                                <IconButton label="Edit" onClick={() => setForm({ editing: r })} icon={Pencil} />
                                                                <IconButton label="Remove" onClick={() => setRemoving(r)} icon={Trash2} />
                                                            </>
                                                        )
                                                    }
                                                />
                                            ))}
                                    </ul>
                                </div>
                            ))
                    )}
                </section>

                <section className="from-primary/8 animate-fade-up rounded-2xl border bg-gradient-to-br to-transparent p-5 [animation-delay:140ms]">
                    <p className="flex items-center gap-2 text-sm font-semibold">
                        <Scale className="text-primary size-4" /> Next: eligibility check
                    </p>
                    <p className="text-muted-foreground mt-1.5 text-sm">
                        {requirements.length
                            ? `ProcurPilot checks each of the ${requirements.length} confirmed requirements against your company profile and vault, using the rule shown on it.`
                            : 'Confirm at least one requirement, then check it against your company profile and vault.'}
                    </p>
                    <div className="mt-3 flex flex-wrap gap-2">
                        {editable && requirements.length > 0 && (
                            <Button size="sm" disabled={busy} onClick={() => post(route('tenders.eligibility.run', tender.id))}>
                                <Scale className="size-4" /> Check eligibility
                            </Button>
                        )}
                        {tender.stage !== 'requirements' && tender.stage !== 'extraction' && (
                            <Button size="sm" variant="outline" asChild>
                                <Link href={route('tenders.eligibility', tender.id)}>See the last check</Link>
                            </Button>
                        )}
                    </div>
                </section>
            </div>

            {editable && (
                <>
                    <RequirementFormDialog tender={tender} editing={form?.editing} open={form !== null} onOpenChange={(o) => !o && setForm(null)} />
                    <Dialog open={removing !== null} onOpenChange={(o) => !o && setRemoving(null)}>
                        <DialogContent className="sm:max-w-md">
                            <DialogHeader>
                                <DialogTitle>{removing?.confirmed ? `Remove ${removing.code}?` : 'Dismiss this suggestion?'}</DialogTitle>
                                <DialogDescription>
                                    {removalNeedsApproval(removing)
                                        ? `“${removing?.title}” is mandatory, so removing it makes the tender easier to pass. An owner has to approve it; until then it stays.`
                                        : `“${removing?.title}” will no longer be checked. The removal is recorded in the activity log.`}
                                </DialogDescription>
                            </DialogHeader>
                            {removalNeedsApproval(removing) && (
                                <label className="block space-y-1.5">
                                    <span className="text-sm font-medium">Why should it go?</span>
                                    <textarea
                                        value={removeReason}
                                        onChange={(e) => setRemoveReason(e.target.value)}
                                        rows={2}
                                        placeholder="e.g. It describes the council’s own duty, not something we have to do."
                                        className="border-input placeholder:text-muted-foreground focus-visible:ring-ring/50 w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                    />
                                </label>
                            )}
                            <DialogFooter>
                                <Button variant="ghost" onClick={() => setRemoving(null)}>
                                    Cancel
                                </Button>
                                <Button
                                    variant="destructive"
                                    disabled={removalNeedsApproval(removing) && removeReason.trim().length < 10}
                                    onClick={() =>
                                        removing &&
                                        router.delete(route('tenders.requirements.destroy', [tender.id, removing.id]), {
                                            data: removalNeedsApproval(removing) ? { reason: removeReason.trim() } : {},
                                            preserveScroll: true,
                                            onFinish: () => {
                                                setRemoving(null);
                                                setRemoveReason('');
                                            },
                                        })
                                    }
                                >
                                    {removalNeedsApproval(removing)
                                        ? 'Ask an owner to approve'
                                        : removing?.confirmed
                                          ? 'Remove requirement'
                                          : 'Dismiss'}
                                </Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>
                </>
            )}
        </AppLayout>
    );
}

function RequirementRow({
    req: r,
    actions,
    choice,
    onApprove,
    onReject,
}: {
    req: Requirement;
    actions?: React.ReactNode;
    /** Help me choose: what ProcurPilot would do with this suggestion, and why */
    choice?: { verdict?: 'confirm' | 'dismiss'; reason: string };
    /** Owners only: decide a change someone else asked for */
    onApprove?: (r: Requirement) => void;
    onReject?: (r: Requirement) => void;
}) {
    const where = [r.source.documentName, r.source.page ? `page ${r.source.page}` : null, r.source.section ? `clause ${r.source.section}` : null]
        .filter(Boolean)
        .join(' · ');

    return (
        <li className="flex flex-col gap-3 px-4 py-3.5 sm:flex-row sm:items-start sm:px-5">
            <div className="min-w-0 flex-1 space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                    {r.confirmed && r.code && <span className="text-muted-foreground font-mono text-xs">{r.code}</span>}
                    <CategoryBadge category={r.category} />
                    <KindBadge kind={requirementKind(r)} />
                    <span className="text-muted-foreground text-xs">{topicLabels[r.topic]}</span>
                    {r.category === 'scored' && r.weight ? <span className="text-muted-foreground text-xs">· {r.weight}%</span> : null}
                    {r.ai && <AiBadge ai={r.ai} />}
                </div>
                <p className="text-sm leading-snug font-medium">{r.title}</p>
                {r.ai?.reason && <p className="text-muted-foreground text-xs leading-relaxed">{r.ai.reason}</p>}
                {r.source.quote && r.source.quote !== r.title && (
                    <blockquote className="text-muted-foreground border-l-2 pl-3 text-xs leading-relaxed">“{r.source.quote}”</blockquote>
                )}
                <div className="flex flex-wrap items-center gap-x-4 gap-y-1 text-xs">
                    <span className={cn('flex items-center gap-1', r.check ? 'text-primary' : 'text-muted-foreground')}>
                        <Scale className="size-3.5" /> {describeCheck(r.check)}
                    </span>
                    {where && (
                        <span className="text-muted-foreground flex items-center gap-1">
                            <FileText className="size-3.5" /> {where}
                        </span>
                    )}
                </div>
                {choice?.verdict && (
                    <p
                        className={cn(
                            'flex items-start gap-1.5 rounded-md px-2 py-1 text-xs',
                            choice.verdict === 'confirm' ? 'bg-status-met/10 text-status-met' : 'bg-muted text-muted-foreground',
                        )}
                    >
                        <Wand2 className="mt-px size-3.5 shrink-0" />
                        <span>
                            <b className="font-medium">{choice.verdict === 'confirm' ? 'Will confirm' : 'Will dismiss'}</b>
                            {choice.reason ? `: ${choice.reason}` : ''}
                        </span>
                    </p>
                )}
                {r.humanEdit && <EditedNote edit={r.humanEdit} />}
                {r.pending && <PendingNote req={r} onApprove={onApprove} onReject={onReject} />}
            </div>
            {actions && <div className="flex shrink-0 items-center gap-1">{actions}</div>}
        </li>
    );
}

/** "Read by ProcurPilot · 92% sure". Below 70% it is flagged for a closer look. */
function AiBadge({ ai }: { ai: NonNullable<Requirement['ai']> }) {
    const unsure = ai.confidence < 70;
    return (
        <span
            className={cn(
                'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium',
                unsure
                    ? 'bg-amber-50 text-amber-900 dark:bg-amber-500/10 dark:text-amber-200'
                    : 'bg-violet-50 text-violet-800 dark:bg-violet-500/10 dark:text-violet-200',
            )}
            title={ai.reason}
        >
            <Sparkles className="size-3" /> Read by ProcurPilot · {ai.confidence}% sure{unsure ? ' · check it' : ''}
        </span>
    );
}

/** The same line written slightly differently ("Response to M-1 limited to a maximum of 500 words" and "M-1 response maximum 500 words") counts once. */
function uniqueBy<T>(items: T[], text: (item: T) => string): T[] {
    const key = (t: string) =>
        t
            .toLowerCase()
            .replace(/[^a-z0-9%]+/g, ' ')
            .split(' ')
            .filter(
                (w) =>
                    w &&
                    ![
                        'a',
                        'an',
                        'the',
                        'is',
                        'are',
                        'to',
                        'of',
                        'for',
                        'in',
                        'limited',
                        'maximum',
                        'max',
                        'all',
                        'each',
                        'must',
                        'required',
                        'be',
                        'tenderers',
                        'answer',
                        'response',
                        'description',
                        'contract',
                        'sections',
                        'section',
                        'and',
                    ].includes(w),
            )
            .sort()
            .join(' ');
    const seen = new Set<string>();
    return items.filter((i) => {
        const k = key(text(i));
        if (seen.has(k)) return false;
        seen.add(k);
        return true;
    });
}

/** What Claude read across the documents: a wrong-tender warning, how bids are scored, and the submission rules. */
function AiFindings({ documents }: { documents: TenderDocument[] }) {
    const read = documents.filter((d) => d.ai && !d.ai.error);
    const mismatched = read.filter((d) => d.ai?.mismatch);
    // Each lot's document often repeats the same lines: show each once.
    const scoring = uniqueBy(
        read.flatMap((d) => d.ai?.scoring ?? []),
        (s) => s.criterion,
    );
    const rules = uniqueBy(
        read.flatMap((d) => (d.ai?.submissionRules ?? []).map((r) => ({ ...r, doc: d.name }))),
        (r) => r.rule,
    );
    if (read.length === 0) {
        return null;
    }

    return (
        <div className="animate-fade-up space-y-4 [animation-delay:40ms]">
            {mismatched.map((d) => (
                <section key={d.id} role="alert" className="border-destructive/40 bg-destructive/5 rounded-2xl border p-5">
                    <h2 className="text-destructive flex items-center gap-2 font-semibold tracking-tight">
                        <AlertTriangle className="size-4" /> Wrong tender? “{d.name}”
                    </h2>
                    <p className="mt-1 max-w-3xl text-sm">
                        {d.ai?.mismatch?.reason ||
                            `This document is for ${d.ai?.mismatch?.buyer ?? 'another buyer'}${d.ai?.mismatch?.reference ? `, ref ${d.ai.mismatch.reference}` : ''}.`}
                    </p>
                    <p className="text-muted-foreground mt-1 text-xs">
                        Check the file. If it was uploaded here by mistake, remove it on the Documents page and dismiss its suggestions.
                    </p>
                </section>
            ))}

            {(scoring.length > 0 || rules.length > 0) && (
                <div className="grid gap-4 lg:grid-cols-2">
                    {scoring.length > 0 && (
                        <section className="bg-card rounded-2xl border p-5">
                            <h2 className="flex items-center gap-2 font-semibold tracking-tight">
                                <BarChart3 className="text-primary size-4" /> How bids are scored
                            </h2>
                            <p className="text-muted-foreground text-xs">Read by ProcurPilot. Scoring information, not requirements.</p>
                            <ul className="mt-3 space-y-1.5 text-sm">
                                {scoring.map((s, i) => (
                                    <li key={i} className="flex justify-between gap-4">
                                        <span>{s.criterion}</span>
                                        {s.weight !== null && <span className="font-medium tabular-nums">{s.weight}%</span>}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                    {rules.length > 0 && (
                        <section className="bg-card rounded-2xl border p-5">
                            <h2 className="flex items-center gap-2 font-semibold tracking-tight">
                                <ClipboardList className="text-primary size-4" /> Submission rules
                            </h2>
                            <p className="text-muted-foreground text-xs">Read by ProcurPilot. How and where to submit the bid.</p>
                            <ul className="mt-3 list-disc space-y-1.5 pl-5 text-sm">
                                {rules.map((r, i) => (
                                    <li key={i}>{r.rule}</li>
                                ))}
                            </ul>
                        </section>
                    )}
                </div>
            )}
        </div>
    );
}

function IconButton({ label, onClick, icon: Icon }: { label: string; onClick: () => void; icon: typeof Pencil }) {
    return (
        <Button variant="ghost" size="icon" className="text-muted-foreground size-8" onClick={onClick} aria-label={label} title={label}>
            <Icon className="size-4" />
        </Button>
    );
}

/** How a requirement read before a person changed it, and their reason. */
function EditedNote({ edit }: { edit: NonNullable<Requirement['humanEdit']> }) {
    const was = edit.was;
    return (
        <p className="flex items-start gap-1.5 rounded-md bg-amber-50 px-2 py-1 text-xs text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
            <PencilLine className="mt-0.5 size-3.5 shrink-0" />
            <span>
                <span className="font-medium">Changed by {edit.by}</span>
                {was && (
                    <>
                        {' '}
                        · read as {categoryMeta[was.category].label}, {describeCheck(was.check).toLowerCase()}
                    </>
                )}{' '}
                · “{edit.reason}”
            </span>
        </p>
    );
}

/** A change that makes it easier to pass, waiting for an owner. Owners can decide it here. */
function PendingNote({
    req: r,
    onApprove,
    onReject,
}: {
    req: Requirement;
    onApprove?: (r: Requirement) => void;
    onReject?: (r: Requirement) => void;
}) {
    const p = r.pending!;
    const what = p.remove
        ? 'remove it'
        : [
              p.category && p.category !== r.category ? `make it ${categoryMeta[p.category].label}` : null,
              p.check ? `check it by: ${describeCheck(p.check.type === 'judgement' ? null : (p.check as RequirementCheck)).toLowerCase()}` : null,
          ]
              .filter(Boolean)
              .join(' and ');
    return (
        <div className="border-status-partial/30 bg-status-partial/[0.06] flex flex-col gap-2 rounded-md border px-2.5 py-2 text-xs sm:flex-row sm:items-center sm:justify-between">
            <p className="flex items-start gap-1.5">
                <ShieldAlert className="text-status-partial mt-0.5 size-3.5 shrink-0" />
                <span>
                    <span className="font-medium">Waiting for an owner:</span> {p.by} asked to {what || 'change it'} · “{p.reason}”
                </span>
            </p>
            {onApprove && onReject && (
                <span className="flex shrink-0 gap-1.5">
                    <Button size="sm" variant="outline" className="h-7" onClick={() => onReject(r)}>
                        Turn down
                    </Button>
                    <Button size="sm" className="h-7" onClick={() => onApprove(r)}>
                        Approve
                    </Button>
                </span>
            )}
        </div>
    );
}

/** "Help me choose": ProcurPilot picks the lots that suit the company and sorts the suggestions. Nothing changes until Apply. */
function HelpMeChoose({
    triage,
    lots,
    setLots,
    plan,
    sorting,
    error,
    busy,
    onSort,
    onApply,
}: {
    triage: Triage | null;
    lots: string[];
    setLots: (l: string[]) => void;
    plan: Record<string, 'confirm' | 'dismiss'>;
    sorting: boolean;
    error: string | null;
    busy: boolean;
    onSort: () => void;
    onApply: () => void;
}) {
    const confirm = Object.values(plan).filter((p) => p === 'confirm').length;
    const dismiss = Object.values(plan).filter((p) => p === 'dismiss').length;
    const why = (key: string) => triage?.recommended.find((r) => r.key === key)?.reason;

    return (
        <section className="animate-fade-up rounded-2xl border border-violet-200 bg-violet-50/60 p-5 dark:border-violet-500/30 dark:bg-violet-500/5">
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 className="flex items-center gap-2 font-semibold tracking-tight">
                        <Wand2 className="size-4 text-violet-600" /> Not sure which to confirm?
                    </h2>
                    <p className="text-muted-foreground mt-1 max-w-2xl text-sm">
                        ProcurPilot finds the tender’s lots, suggests the ones that suit your company, and sorts the list: what applies to you, what’s
                        only for other lots, repeats and guidance. You check it, then apply it in one click.
                    </p>
                </div>
                <Button size="sm" variant={triage ? 'outline' : 'default'} disabled={sorting || busy} onClick={onSort}>
                    {sorting ? (
                        <>
                            <Loader2 className="size-4 animate-spin" /> Sorting… (up to a minute)
                        </>
                    ) : (
                        <>
                            <Wand2 className="size-4" /> {triage ? 'Sort again' : 'Help me choose'}
                        </>
                    )}
                </Button>
            </div>
            {error && (
                <p role="alert" className="text-destructive mt-3 text-sm">
                    {error}
                </p>
            )}

            {triage && (
                <div className="mt-4 space-y-4">
                    {triage.recommended.length === 0 && (
                        <div
                            role="alert"
                            className="rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-100"
                        >
                            <p className="font-medium">
                                {triage.lots.length > 0
                                    ? 'No lot looks like a good fit for your company'
                                    : 'This tender doesn’t look like a good fit for your company'}
                            </p>
                            <p className="mt-0.5 text-xs">
                                {triage.noFit ??
                                    'ProcurPilot didn’t find anything in your profile or evidence that matches what this tender asks for.'}{' '}
                                You can still tick a lot if you know better, or skip this tender.
                            </p>
                        </div>
                    )}
                    {triage.lots.length > 0 ? (
                        <div>
                            <p className="text-sm font-medium">Which lots are you bidding for?</p>
                            <p className="text-muted-foreground text-xs">Ticked: ProcurPilot’s suggestion for your company. Change it if you like.</p>
                            <ul className="mt-2 grid gap-2 sm:grid-cols-2">
                                {triage.lots.map((l) => {
                                    const on = lots.includes(l.key);
                                    return (
                                        <li key={l.key}>
                                            <label
                                                className={cn(
                                                    'bg-card flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-sm',
                                                    on && 'border-violet-400 ring-1 ring-violet-300',
                                                )}
                                            >
                                                <input
                                                    type="checkbox"
                                                    className="mt-0.5"
                                                    checked={on}
                                                    onChange={() => setLots(on ? lots.filter((k) => k !== l.key) : [...lots, l.key])}
                                                />
                                                <span>
                                                    <b className="font-medium">Lot {l.key}</b>
                                                    {l.name ? `: ${l.name}` : ''}
                                                    {why(l.key) && <span className="text-muted-foreground mt-0.5 block text-xs">{why(l.key)}</span>}
                                                </span>
                                            </label>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    ) : (
                        <p className="text-muted-foreground text-sm">This tender isn’t split into lots.</p>
                    )}

                    <div className="flex flex-col gap-2 border-t border-violet-200 pt-3 sm:flex-row sm:items-center sm:justify-between dark:border-violet-500/30">
                        <p className="text-sm">
                            <b className="font-medium">{confirm}</b> to confirm, <b className="font-medium">{dismiss}</b> to dismiss. Each one says
                            why below.
                        </p>
                        <Button size="sm" disabled={busy || sorting || confirm + dismiss === 0} onClick={onApply}>
                            <CheckCheck className="size-4" /> Apply
                        </Button>
                    </div>
                </div>
            )}
        </section>
    );
}
