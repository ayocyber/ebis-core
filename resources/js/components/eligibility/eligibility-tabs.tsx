import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ListChecks, Wrench } from 'lucide-react';

/**
 * Eligibility and gap analysis are one step: a single check produces both the result for each
 * requirement and the plan to fix what isn't met. These tabs switch between the two views.
 */
export function EligibilityTabs({ tenderId, active, gapCount }: { tenderId: string; active: 'results' | 'gaps'; gapCount?: number }) {
    const tabs = [
        { id: 'results' as const, label: 'Results', hint: 'Can we bid?', icon: ListChecks, href: route('tenders.eligibility', tenderId) },
        { id: 'gaps' as const, label: 'Gaps to fix', hint: 'How do we fix what’s missing?', icon: Wrench, href: route('tenders.gaps', tenderId) },
    ];

    return (
        <nav aria-label="Eligibility and gaps" className="bg-muted/60 flex w-full max-w-xl rounded-xl border p-1">
            {tabs.map((t) => {
                const on = t.id === active;
                return (
                    <Link
                        key={t.id}
                        href={t.href}
                        preserveScroll
                        aria-current={on ? 'page' : undefined}
                        className={cn(
                            'flex flex-1 items-center gap-2 rounded-lg px-3 py-2 text-left transition-all',
                            on ? 'bg-card shadow-sm ring-1 ring-black/5 dark:ring-white/10' : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        <t.icon className={cn('size-4 shrink-0', on && 'text-primary')} />
                        <span className="min-w-0">
                            <span className="flex items-center gap-1.5 text-sm font-medium">
                                {t.label}
                                {t.id === 'gaps' && gapCount !== undefined && (
                                    <span className="bg-muted text-muted-foreground rounded-full px-1.5 text-[11px] tabular-nums">{gapCount}</span>
                                )}
                            </span>
                            <span className="text-muted-foreground block truncate text-xs">{t.hint}</span>
                        </span>
                    </Link>
                );
            })}
        </nav>
    );
}
