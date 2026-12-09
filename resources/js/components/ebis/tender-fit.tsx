import { Button } from '@/components/ui/button';
import { sendJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { CircleCheck, CircleHelp, CircleX, Loader2, RefreshCw } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

export type TenderFitResult = {
    verdict: 'good' | 'possible' | 'poor';
    reason: string;
    lots: string[];
    gaps: string[];
    at: string;
};

const look = {
    good: { title: 'Good fit for your company', icon: CircleCheck, box: 'border-status-met/40 bg-status-met/5', text: 'text-status-met' },
    possible: {
        title: 'Possible fit, with gaps',
        icon: CircleHelp,
        box: 'border-status-partial/40 bg-status-partial/5',
        text: 'text-status-partial',
    },
    poor: {
        title: 'Poor fit: probably not one for you',
        icon: CircleX,
        box: 'border-status-not-met/40 bg-status-not-met/5',
        text: 'text-status-not-met',
    },
} as const;

/**
 * "Is this tender for us?": ProcurPilot compares the tender with the company profile and vault,
 * once when the page first opens (if someone who can edit is looking), then on request.
 */
export function TenderFit({
    tenderId,
    initial,
    canCheck,
    editable,
    waiting,
}: {
    tenderId: string;
    initial: TenderFitResult | null;
    canCheck: boolean;
    editable: boolean;
    /** Documents still being read: wait, so the check sees them */
    waiting: boolean;
}) {
    const [fit, setFit] = useState<TenderFitResult | null>(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const tried = useRef(false);

    const check = () => {
        setBusy(true);
        setError(null);
        sendJson<{ fit: TenderFitResult }>('POST', route('tenders.fit', tenderId))
            .then(({ fit: f }) => setFit(f))
            .catch((e: unknown) => setError(e instanceof Error ? e.message : 'ProcurPilot couldn’t check the fit just now.'))
            .finally(() => setBusy(false));
    };

    useEffect(() => {
        if (fit || !canCheck || !editable || waiting || tried.current) return;
        tried.current = true;
        check();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fit, canCheck, editable, waiting]);

    if (!canCheck && !fit) return null;

    if (!fit) {
        return (
            <section className="bg-card animate-fade-up rounded-2xl border p-5" aria-live="polite">
                {busy || (waiting && editable) ? (
                    <p className="text-muted-foreground flex items-center gap-2 text-sm">
                        <Loader2 className="size-4 animate-spin" /> ProcurPilot is checking whether this tender suits your company…
                    </p>
                ) : (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm">{error ?? 'Is this tender for you? ProcurPilot can check it against your profile and evidence.'}</p>
                        {editable && (
                            <Button size="sm" variant="outline" onClick={check}>
                                Check the fit
                            </Button>
                        )}
                    </div>
                )}
            </section>
        );
    }

    const l = look[fit.verdict];
    const Icon = l.icon;
    return (
        <section role={fit.verdict === 'poor' ? 'alert' : undefined} className={cn('animate-fade-up rounded-2xl border p-5', l.box)}>
            <div className="flex flex-wrap items-start justify-between gap-3">
                <h2 className={cn('flex items-center gap-2 font-semibold tracking-tight', l.text)}>
                    <Icon className="size-5" /> {l.title}
                </h2>
                {editable && canCheck && (
                    <Button
                        size="sm"
                        variant="ghost"
                        onClick={check}
                        disabled={busy}
                        title="Check again, e.g. after updating your profile or uploading evidence"
                    >
                        {busy ? <Loader2 className="size-4 animate-spin" /> : <RefreshCw className="size-4" />} Check again
                    </Button>
                )}
            </div>
            <p className="mt-1.5 max-w-3xl text-sm">{fit.reason}</p>
            {fit.lots.length > 0 && fit.verdict !== 'poor' && (
                <p className="text-muted-foreground mt-2 text-xs">
                    Lots that fit: <b className="text-foreground font-medium">{fit.lots.map((k) => `Lot ${k}`).join(', ')}</b>
                </p>
            )}
            {fit.gaps.length > 0 && (
                <div className="mt-2">
                    <p className="text-muted-foreground text-xs">You’d need:</p>
                    <ul className="mt-1 list-disc space-y-0.5 pl-5 text-sm">
                        {fit.gaps.map((g) => (
                            <li key={g}>{g}</li>
                        ))}
                    </ul>
                </div>
            )}
            {error && <p className="text-status-not-met mt-2 text-xs">{error}</p>}
            <p className="text-muted-foreground mt-3 text-xs">
                Checked by ProcurPilot against your company profile and evidence vault. Guidance only: you decide whether to bid.
            </p>
        </section>
    );
}
