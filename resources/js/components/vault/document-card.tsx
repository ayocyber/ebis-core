import { formatBytes } from '@/lib/ebis';
import { cn } from '@/lib/utils';
import { expiryLabel, expiryMeta, expiryState, vaultCategoryMeta } from '@/lib/vault';
import type { VaultDocument } from '@/types/ebis';
import { AlertTriangle } from 'lucide-react';

export function ExpiryPill({ doc, className }: { doc: VaultDocument; className?: string }) {
    const { state, days } = expiryState(doc);
    return (
        <span
            title={expiryLabel(days)}
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ring-1 ring-inset',
                expiryMeta[state].pill,
                className,
            )}
        >
            <span className={cn('size-1.5 rounded-full', expiryMeta[state].dot)} />
            {expiryMeta[state].label}
        </span>
    );
}

export function DocIcon({ doc, className }: { doc: Pick<VaultDocument, 'category'>; className?: string }) {
    const Icon = vaultCategoryMeta[doc.category].icon;
    return (
        <span className={cn('bg-primary/8 text-primary dark:bg-primary/15 flex size-10 shrink-0 items-center justify-center rounded-xl', className)}>
            <Icon className="size-5" />
        </span>
    );
}

export function DocumentCard({ doc, onOpen, style }: { doc: VaultDocument; onOpen: () => void; style?: React.CSSProperties }) {
    const { state, days } = expiryState(doc);
    const urgent = state === 'expired' || state === 'expiring';
    // AI found it is the wrong file: say that first; its expiry date means nothing.
    const wrong = doc.check?.wrong === true;
    const wrongNote = doc.check?.notes.find((n) => n.wrong)?.text;

    if (wrong) {
        return (
            <button
                onClick={onOpen}
                style={style}
                className={cn(
                    'bg-card animate-fade-up group border-status-not-met/40 flex flex-col gap-4 rounded-xl border p-4 text-left transition-all',
                    'hover:border-status-not-met/60 focus-visible:ring-ring/40 outline-none focus-visible:ring-2',
                )}
            >
                <div className="flex items-start gap-3">
                    <DocIcon doc={doc} />
                    <div className="min-w-0 flex-1">
                        <p className="leading-snug font-semibold tracking-tight">{doc.title}</p>
                        <p className="text-muted-foreground truncate text-xs">{doc.fileName}</p>
                    </div>
                </div>

                <div className="bg-status-not-met/5 rounded-lg p-2.5 text-sm">
                    <p className="text-status-not-met font-medium">{wrongNote}</p>
                    {doc.check?.foundInstead && (
                        <p className="text-muted-foreground mt-1 line-clamp-3 text-xs">ProcurPilot read it as: {doc.check.foundInstead}</p>
                    )}
                </div>

                <div className="mt-auto flex flex-wrap items-center justify-between gap-2 border-t pt-3">
                    <span className="bg-status-not-met/10 text-status-not-met ring-status-not-met/30 inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset">
                        <AlertTriangle className="size-3" /> Wrong document?
                    </span>
                    <span className="text-muted-foreground text-xs">Replace it with the real one</span>
                </div>
            </button>
        );
    }

    return (
        <button
            onClick={onOpen}
            style={style}
            className={cn(
                'bg-card animate-fade-up group flex flex-col gap-4 rounded-xl border p-4 text-left transition-all',
                'hover:border-primary/25 focus-visible:ring-ring/40 outline-none hover:shadow-[0_8px_30px_-16px_var(--glow)] focus-visible:ring-2',
                urgent && (state === 'expired' ? 'border-status-not-met/30' : 'border-status-partial/35'),
            )}
        >
            <div className="flex items-start gap-3">
                <DocIcon doc={doc} />
                <div className="min-w-0 flex-1">
                    <p className="leading-snug font-semibold tracking-tight">{doc.title}</p>
                    <p className="text-muted-foreground truncate text-xs">
                        {[doc.issuer, doc.reference].filter(Boolean).join(' · ') || vaultCategoryMeta[doc.category].label}
                    </p>
                </div>
            </div>

            <p className="text-muted-foreground line-clamp-2 text-sm">{doc.summary}</p>

            <div className="mt-auto flex flex-wrap items-center justify-between gap-2 border-t pt-3">
                <ExpiryPill doc={doc} />
                <span className="text-muted-foreground flex items-center gap-3 text-xs">
                    {doc.check?.status === 'warnings' && (
                        <span
                            className="text-status-partial flex items-center gap-1 font-medium"
                            title="The content check found something to look at"
                        >
                            <AlertTriangle className="size-3.5" /> Check
                        </span>
                    )}
                    <span
                        className={cn(
                            urgent && 'font-medium',
                            state === 'expired' && 'text-status-not-met',
                            state === 'expiring' && 'text-status-partial',
                        )}
                    >
                        {doc.expiresAt ? expiryLabel(days) : formatBytes(doc.sizeBytes)}
                    </span>
                </span>
            </div>
        </button>
    );
}
