import { Head, router, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { ApprovalCardView, DecidedRow } from '@/components/inbox/approval-card';
import { decisionsFor, kindLabel } from '@/components/inbox/types';
import type { Decision, InboxApproval } from '@/components/inbox/types';
import { PageHeader } from '@/components/workspace/page-header';
import { cn } from '@/lib/utils';

type Props = {
    pending: InboxApproval[];
    decided: InboxApproval[];
    counts: Record<string, number>;
    filter: string | null;
};

export default function InboxIndex({ pending, decided, counts, filter }: Props) {
    const { auth } = usePage().props;
    const [kind, setKind] = useState<string | null>(filter ?? null);
    const [focusId, setFocusId] = useState<number | null>(null);
    const [busy, setBusy] = useState<number | null>(null);

    useEcho(`App.Models.User.${auth.user.id}`, '.inbox.updated', () => {
        router.reload();
    });

    const kinds = useMemo(() => Object.keys(counts ?? {}), [counts]);
    const visible = useMemo(
        () => pending.filter((a) => !kind || a.kind === kind),
        [pending, kind],
    );
    const visibleDecided = useMemo(
        () => decided.filter((a) => !kind || a.kind === kind),
        [decided, kind],
    );
    const focused = visible.find((a) => a.id === focusId) ?? visible[0] ?? null;

    const decide = useCallback((a: InboxApproval, d: Decision, note?: string) => {
        setBusy(a.id);
        router.post(
            `/approvals/${a.id}/decide`,
            {
                decision: d.decision,
                ...(d.extra ?? {}),
                ...(note ? { note } : {}),
            },
            { preserveScroll: true, onFinish: () => setBusy(null) },
        );
    }, []);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const t = e.target as HTMLElement | null;
            if (
                e.metaKey ||
                e.ctrlKey ||
                e.altKey ||
                (t &&
                    (t.isContentEditable ||
                        ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName)))
            ) {
                return;
            }
            if (visible.length === 0) return;
            const idx = Math.max(0, visible.findIndex((a) => a.id === focused?.id));
            if (e.key === 'j' || e.key === 'k') {
                const next = visible[Math.min(visible.length - 1, Math.max(0, idx + (e.key === 'j' ? 1 : -1)))];
                setFocusId(next.id);
                document
                    .querySelector(`[data-approval-id="${next.id}"]`)
                    ?.scrollIntoView({ block: 'nearest' });
            } else if ((e.key === 'a' || e.key === 'd') && focused && busy === null) {
                const { primary, deny } = decisionsFor(focused);
                decide(focused, e.key === 'a' ? primary : deny);
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [visible, focused, busy, decide]);

    const total = pending.length;

    return (
        <>
            <Head title="Needs you" />
            <PageHeader
                title="Needs you"
                subtitle={
                    total > 0
                        ? `${total} decision${total === 1 ? '' : 's'} waiting · only these send notifications`
                        : undefined
                }
            />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-6 px-4 py-6 md:px-6">
                {kinds.length > 0 && (
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Filter by kind">
                        {[null, ...kinds].map((k) => (
                            <button
                                key={k ?? 'all'}
                                type="button"
                                onClick={() => setKind(k)}
                                aria-pressed={kind === k}
                                className={cn(
                                    'min-h-9 rounded-full border px-3.5 text-[13px] font-medium',
                                    kind === k
                                        ? 'border-brand bg-brand-soft text-brand-hover'
                                        : 'border-line-strong bg-white text-ink-2 hover:bg-hover dark:bg-card',
                                )}
                            >
                                {k ? `${kindLabel(k)} · ${counts[k]}` : `All · ${total}`}
                            </button>
                        ))}
                    </div>
                )}

                {visible.length === 0 ? (
                    <div className="rounded-xl border border-dashed border-line-strong px-6 py-16 text-center text-[15px] text-ink-3">
                        Nothing needs you right now.
                    </div>
                ) : (
                    <>
                        <div className="flex flex-col gap-4">
                            {visible.map((a) => (
                                <ApprovalCardView
                                    key={a.id}
                                    a={a}
                                    focused={focused?.id === a.id}
                                    busy={busy === a.id}
                                    onFocus={() => setFocusId(a.id)}
                                    onDecide={(d, note) => decide(a, d, note)}
                                />
                            ))}
                        </div>
                        <p className="hidden text-xs text-ink-3 md:block">
                            Keyboard: j / k to move, a to approve, d to deny.
                        </p>
                    </>
                )}

                {visibleDecided.length > 0 && (
                    <section aria-labelledby="decided" className="flex flex-col gap-2">
                        <h2
                            id="decided"
                            className="text-xs font-semibold tracking-[.05em] text-ink-3 uppercase"
                        >
                            Decided
                        </h2>
                        <ul className="m-0 list-none overflow-hidden rounded-xl border border-line bg-white p-0 dark:bg-card">
                            {visibleDecided.map((a) => (
                                <DecidedRow key={a.id} a={a} />
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </>
    );
}
