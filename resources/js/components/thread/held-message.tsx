import { router } from '@inertiajs/react';
import { ShieldAlert, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { jsonRequest } from './api';
import type { ThreadMessage } from './types';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import type { MemberCard } from '@/types';

type Held = {
    reason?: string;
    kind?: 'quoting' | 'access';
    kbs?: { id: number; name: string; slug: string }[];
    members_without_access?: (MemberCard & { lacks_kb_ids?: number[] })[];
    can_decide?: boolean;
    can_grant?: boolean;
    waiting?: boolean;
    resolved?: string;
};

type Decision = 'post_anyway' | 'cancel' | 'grant';

/**
 * A reply held by the channel-sharing check (docs/design/Warning.dc.html). The invoker and the owner get the
 * decision card; everyone else only sees that a message is waiting.
 */
export function HeldMessage({ message }: { message: ThreadMessage }) {
    const held = (message.meta?.held ?? {}) as Held;
    const lacking = held.members_without_access ?? [];
    const [selected, setSelected] = useState<number[]>(() => lacking.map((m) => m.id));
    const [busy, setBusy] = useState<Decision | null>(null);
    const [error, setError] = useState<string | null>(null);

    if (held.waiting || (!held.reason && !held.kbs)) {
        return (
            <div className="flex max-w-[680px] items-center gap-2 rounded-[10px] border border-dashed border-line-strong bg-white/60 px-3.5 py-2.5 text-[13px] text-ink-3 dark:bg-transparent">
                <ShieldAlert className="size-4 text-attention" aria-hidden />A message is waiting for review
            </div>
        );
    }

    const kbNames = (held.kbs ?? []).map((k) => k.name);
    const author = message.author.name;
    const quoting = held.kind === 'quoting';
    const canDecide = !!held.can_decide;

    const decide = async (decision: Decision) => {
        setBusy(decision);
        setError(null);
        const res = await jsonRequest('POST', `/knowledge/held/${message.id}/decide`, {
            decision,
            ...(decision === 'grant' ? { member_ids: selected } : {}),
        });
        setBusy(null);
        if (!res.ok) {
            setError(res.error);

            return;
        }
        router.reload({ only: ['messages', 'active_threads'] });
    };

    const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

    return (
        <div role="region" aria-label="Reply held for your decision" className="max-w-[680px] overflow-hidden rounded-xl border border-attention/40 bg-white dark:bg-card">
            <div className="flex items-center gap-2.5 bg-attention-soft px-4 py-3 text-[13px] text-attention-ink dark:text-attention">
                <TriangleAlert className="size-4 shrink-0" aria-hidden />
                <strong className="flex-1">
                    {author}&apos;s reply is held{canDecide ? ' – only you can see this' : ''}
                </strong>
            </div>
            <div className="flex flex-col gap-4 px-5 py-4">
                {quoting ? (
                    <p className="text-[15px] leading-relaxed">
                        The reply quotes <strong>{kbNames.join(', ')}</strong>, which doesn&apos;t allow agents to quote it in channels.
                    </p>
                ) : (
                    <p className="text-[15px] leading-relaxed">
                        The reply quotes the <strong>{kbNames.join(', ')}</strong> knowledge base{kbNames.length === 1 ? '' : 's'}.{' '}
                        {lacking.length === 1 ? 'One member' : `${lacking.length} members`} of this channel can&apos;t see {kbNames.length === 1 ? 'it' : 'them'}:
                    </p>
                )}

                {!quoting && lacking.length > 0 && (
                    <ul className="flex flex-col gap-2.5">
                        {lacking.map((m) => (
                            <li key={m.id}>
                                <label className="flex items-center gap-3 text-sm">
                                    {canDecide && held.can_grant && (
                                        <input
                                            type="checkbox"
                                            checked={selected.includes(m.id)}
                                            onChange={() => toggle(m.id)}
                                            className="size-[18px] accent-brand"
                                        />
                                    )}
                                    <MemberAvatar member={m} size="sm" />
                                    <span>
                                        <strong>{m.name}</strong> · {m.kind === 'agent' ? 'Agent' : 'Member'}
                                    </span>
                                </label>
                            </li>
                        ))}
                    </ul>
                )}

                {message.body && (
                    <div className="rounded-lg bg-canvas px-3.5 py-3 text-sm leading-relaxed text-ink-3">
                        <span className="mb-1 block text-xs font-semibold text-ink-3">Preview</span>
                        <span className="whitespace-pre-wrap">{message.body}</span>
                    </div>
                )}

                {canDecide ? (
                    <>
                        <div className="flex flex-wrap gap-2.5">
                            {held.can_grant && (
                                <button
                                    type="button"
                                    disabled={busy !== null || selected.length === 0}
                                    onClick={() => decide('grant')}
                                    className="min-h-10 rounded-lg bg-brand px-[18px] text-sm font-semibold text-white shadow-[inset_0_1px_0_rgba(255,255,255,.22),0_6px_18px_-6px_rgba(43,89,255,.65)] hover:bg-brand-hover disabled:opacity-50"
                                >
                                    Grant read access and post
                                </button>
                            )}
                            <button
                                type="button"
                                disabled={busy !== null}
                                onClick={() => decide('post_anyway')}
                                className="min-h-10 rounded-lg border border-line-strong bg-white px-4 text-sm font-medium text-ink hover:bg-hover disabled:opacity-50 dark:bg-card"
                            >
                                Post anyway
                            </button>
                            <button
                                type="button"
                                disabled={busy !== null}
                                onClick={() => decide('cancel')}
                                className="min-h-10 rounded-lg border border-line-strong bg-white px-4 text-sm font-medium text-ink hover:bg-hover disabled:opacity-50 dark:bg-card"
                            >
                                Cancel
                            </button>
                        </div>
                        {error && (
                            <p role="alert" className="text-xs text-danger">
                                {error}
                            </p>
                        )}
                        <span className="text-xs text-ink-3">
                            {held.can_grant
                                ? `You can grant access because you can see ${kbNames.join(', ')}. Grants are logged and the owner is notified.`
                                : quoting
                                  ? 'Only the owner can change whether this knowledge base may be quoted.'
                                  : `You can't grant access because you can't read ${kbNames.length === 1 ? 'this knowledge base' : 'all of these'} yourself.`}
                        </span>
                    </>
                ) : (
                    <span className="text-xs text-ink-3">Waiting for the owner to decide.</span>
                )}
            </div>
        </div>
    );
}
