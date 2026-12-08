import { CategoryBadge, KindBadge } from '@/components/ebis/badges';
import { TenderHeader } from '@/components/ebis/tender-header';
import { RequirementFormDialog } from '@/components/requirements/requirement-form-dialog';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import AppLayout from '@/layouts/app-layout';
import { categoryMeta, topicLabels } from '@/lib/ebis';
import { requirementKind } from '@/lib/requirement-kind';
import { describeCheck } from '@/lib/requirements';
import { canEdit, isOwner } from '@/lib/roles';
import { cn } from '@/lib/utils';
import { type SharedData } from '@/types';
import type { Requirement, RequirementCategory, RequirementCheck, Tender } from '@/types/ebis';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    ArrowLeft,
    Check,
    CheckCheck,
    ExternalLink,
    FileSearch,
    FileText,
    ListChecks,
    PackageOpen,
    Pencil,
    PencilLine,
    Plus,
    Scale,
    ShieldAlert,
    Trash2,
    X,
} from 'lucide-react';
import { useState } from 'react';

const order: RequirementCategory[] = ['mandatory', 'scored', 'informational'];

export default function LiveRequirements({
    tender,
    requirements,
    suggestions,
}: {
    tender: Tender;
    requirements: Requirement[];
    suggestions: Requirement[];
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
    onApprove,
    onReject,
}: {
    req: Requirement;
    actions?: React.ReactNode;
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
                </div>
                <p className="text-sm leading-snug font-medium">{r.title}</p>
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
                {r.humanEdit && <EditedNote edit={r.humanEdit} />}
                {r.pending && <PendingNote req={r} onApprove={onApprove} onReject={onReject} />}
            </div>
            {actions && <div className="flex shrink-0 items-center gap-1">{actions}</div>}
        </li>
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
