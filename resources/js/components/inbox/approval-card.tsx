import { Link } from '@inertiajs/react';
import { Check, ExternalLink, X } from 'lucide-react';
import { useState } from 'react';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { timeAgo } from '@/components/workspace/agent-status';
import { cn } from '@/lib/utils';
import { decisionsFor, kindLabel } from './types';
import type { Decision, InboxApproval } from './types';

const btn =
    'inline-flex min-h-12 items-center justify-center rounded-lg px-5 text-sm font-semibold outline-none transition-colors focus-visible:ring-[3px] focus-visible:ring-brand/30 disabled:opacity-50 md:min-h-10';

function DecisionButton({
    d,
    busy,
    onClick,
}: {
    d: Decision;
    busy: boolean;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            disabled={busy}
            onClick={onClick}
            className={cn(
                btn,
                d.tone === 'primary'
                    ? 'bg-brand text-white shadow-[inset_0_1px_0_rgba(255,255,255,.22),0_6px_18px_-6px_rgba(43,89,255,.65)] hover:bg-brand-hover'
                    : 'border border-line-strong bg-white text-ink hover:bg-hover dark:bg-card',
            )}
        >
            {d.label}
        </button>
    );
}

const limitNames: Record<string, string> = {
    monthly_run_limit: 'Runs a month',
    monthly_post_limit: 'Posts a month',
    monthly_cost_limit_micros: 'Cost a month',
    per_run_action_limit: 'Actions per run',
};

const fmtLimit = (k: string, v: unknown) =>
    k === 'monthly_cost_limit_micros'
        ? `$${(Number(v) / 1_000_000).toFixed(2)}`
        : String(v);

function Detail({ a }: { a: InboxApproval }) {
    const p = a.payload ?? {};
    if (a.kind === 'budget_raise') {
        const limits = (p.limits ?? {}) as Record<string, number>;
        const current = (p.current ?? {}) as Record<string, number>;

        return (
            <dl className="grid grid-cols-[140px_1fr] gap-x-4 gap-y-2 text-sm">
                {Object.entries(limits).map(([k, v]) => (
                    <div key={k} className="contents">
                        <dt className="text-ink-3">{limitNames[k] ?? k}</dt>
                        <dd className="m-0 font-medium">
                            {fmtLimit(k, current[k] ?? 0)} {'→'} {fmtLimit(k, v)}
                        </dd>
                    </div>
                ))}
            </dl>
        );
    }
    if (a.kind === 'agent_proposal') {
        const prop = (p.proposal ?? {}) as Record<string, unknown>;
        const rows: [string, string][] = [
            ['Name', `${prop.name ?? ''} (@${prop.handle ?? ''})`],
            ['Role', String(prop.role ?? '')],
            ['Wake policy', String(prop.wake_policy ?? '')],
            ['Scopes', ((prop.scopes as string[]) ?? []).join(', ') || 'none'],
            [
                'Budget',
                `${prop.monthly_run_limit ?? 0} runs, ${prop.monthly_post_limit ?? 0} posts a month, ${fmtLimit('monthly_cost_limit_micros', prop.monthly_cost_limit_micros ?? 0)}`,
            ],
        ];

        return (
            <dl className="grid grid-cols-[110px_1fr] gap-x-4 gap-y-2 text-sm">
                {rows.map(([k, v]) => (
                    <div key={k} className="contents">
                        <dt className="text-ink-3">{k}</dt>
                        <dd className="m-0 font-medium break-words">{v}</dd>
                    </div>
                ))}
            </dl>
        );
    }
    if (a.kind === 'tool_call' && p.args && typeof p.args === 'object') {
        return (
            <pre className="m-0 overflow-x-auto rounded-lg bg-canvas p-3 font-mono text-xs leading-relaxed whitespace-pre-wrap">
                {JSON.stringify(p.args, null, 2)}
            </pre>
        );
    }

    return null;
}

export function ApprovalCardView({
    a,
    focused,
    busy,
    onFocus,
    onDecide,
}: {
    a: InboxApproval;
    focused: boolean;
    busy: boolean;
    onFocus: () => void;
    onDecide: (d: Decision, note?: string) => void;
}) {
    const [note, setNote] = useState('');
    const { primary, deny, others } = decisionsFor(a);
    const steps = a.context?.steps ?? [];
    const draft = a.kind === 'draft_post';
    const wantsNote = a.kind === 'escalation';

    return (
        <article
            data-approval-id={a.id}
            tabIndex={0}
            onFocus={onFocus}
            onClick={onFocus}
            aria-label={a.title}
            className={cn(
                'flex flex-col gap-4 rounded-xl border bg-white p-5 outline-none dark:bg-card',
                focused
                    ? 'border-brand ring-[3px] ring-brand/15'
                    : 'border-line',
            )}
        >
            <header className="flex items-start gap-3">
                {a.requested_by ? (
                    <MemberAvatar member={a.requested_by} size="md" />
                ) : (
                    <span className="size-9 rounded-[10px] bg-ink-4" />
                )}
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <div className="flex items-center justify-between gap-2">
                        <span className="text-[11px] font-semibold tracking-[.05em] text-attention uppercase">
                            {kindLabel(a.kind)}
                        </span>
                        <span className="text-xs text-ink-3">
                            {timeAgo(a.created_at)}
                        </span>
                    </div>
                    <h2 className="font-display text-base leading-snug font-semibold text-pretty">
                        {a.title}
                    </h2>
                    <span className="text-[13px] text-ink-3">
                        {a.requested_by?.name ?? 'System'}
                        {a.requested_by?.agent?.role
                            ? ` · ${a.requested_by.agent.role}`
                            : a.requested_by?.kind === 'human'
                              ? ' · Person'
                              : ''}
                        {a.channel_name ? ` · in ${a.channel_name}` : ''}
                    </span>
                </div>
            </header>

            <div className="flex flex-col gap-2 rounded-lg border border-line bg-canvas/60 p-4">
                <span className="text-xs font-semibold tracking-[.05em] text-ink-3 uppercase">
                    {draft ? 'Draft message' : 'Exactly what will happen'}
                </span>
                <p
                    className={cn(
                        'm-0 text-sm leading-relaxed whitespace-pre-line',
                        draft && 'rounded-lg border border-line bg-white p-3 dark:bg-card',
                    )}
                >
                    {a.action_summary}
                </p>
                <Detail a={a} />
            </div>

            {a.reason && (
                <div className="flex flex-col gap-1">
                    <span className="text-xs font-semibold tracking-[.05em] text-ink-3 uppercase">
                        Why
                    </span>
                    <p className="m-0 text-sm leading-relaxed">{a.reason}</p>
                </div>
            )}

            {steps.length > 0 && (
                <div className="flex flex-col gap-1.5">
                    <span className="text-xs font-semibold tracking-[.05em] text-ink-3 uppercase">
                        Run so far{a.context?.actions_count ? ` · ${a.context.actions_count} actions` : ''}
                    </span>
                    <ol className="m-0 flex list-none flex-col gap-1 p-0 text-[13px] text-ink-2">
                        {steps.map((s, i) => (
                            <li key={i} className="flex items-center gap-2">
                                <span
                                    className={cn(
                                        'size-1.5 shrink-0 rounded-full',
                                        s.status === 'failed' ? 'bg-danger' : 'bg-ink-4',
                                    )}
                                />
                                <span className="truncate">{s.label}</span>
                            </li>
                        ))}
                    </ol>
                </div>
            )}

            {a.link && (
                <Link
                    href={a.link}
                    className="inline-flex w-fit items-center gap-1.5 text-[13px] font-medium"
                >
                    Open the thread <ExternalLink className="size-3.5" />
                </Link>
            )}

            {wantsNote && (
                <input
                    value={note}
                    onChange={(e) => setNote(e.target.value)}
                    placeholder="Optional note for the agent when resuming"
                    aria-label="Note"
                    className="h-10 rounded-lg border border-line-strong bg-white px-3 text-sm outline-none placeholder:text-ink-4 focus-visible:border-brand dark:bg-card"
                />
            )}

            <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                <DecisionButton d={primary} busy={busy} onClick={() => onDecide(primary, note)} />
                <DecisionButton d={deny} busy={busy} onClick={() => onDecide(deny, note)} />
                {others.map((d) => (
                    <DecisionButton key={d.label} d={d} busy={busy} onClick={() => onDecide(d, note)} />
                ))}
            </div>
        </article>
    );
}

export function DecidedRow({ a }: { a: InboxApproval }) {
    const ok = a.status === 'approved';

    return (
        <li className="flex items-center gap-3 border-b border-line px-4 py-3 last:border-0">
            <span
                className={cn(
                    'flex size-6 shrink-0 items-center justify-center rounded-full',
                    ok ? 'bg-success-soft text-success' : 'bg-danger-soft text-danger',
                )}
            >
                {ok ? <Check className="size-3.5" /> : <X className="size-3.5" />}
            </span>
            <div className="flex min-w-0 flex-1 flex-col">
                <span className="truncate text-sm font-medium">{a.title}</span>
                <span className="text-xs text-ink-3">
                    {kindLabel(a.kind)} · {a.decision?.replace(/_/g, ' ') ?? a.status}
                    {a.decided_at ? ` · ${timeAgo(a.decided_at)}` : ''}
                </span>
            </div>
            {a.link && (
                <Link href={a.link} className="text-xs">
                    Thread
                </Link>
            )}
        </li>
    );
}
