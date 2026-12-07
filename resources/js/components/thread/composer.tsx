import { SendHorizontal } from 'lucide-react';
import type { KeyboardEvent } from 'react';
import { useMemo, useRef, useState } from 'react';
import { ReachabilityBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import type { MemberInfo } from './types';

function mentionQuery(text: string, caret: number): { start: number; query: string } | null {
    const before = text.slice(0, caret);
    const m = before.match(/(?:^|[\s(])@([a-z0-9_.-]*)$/i);
    if (!m) {
        return null;
    }

    return { start: caret - m[1].length - 1, query: m[1].toLowerCase() };
}

/**
 * Message composer: Enter sends, Shift+Enter adds a line, "@" opens autocomplete over channel members.
 * Sticks to the bottom of the screen so it stays within thumb reach on mobile.
 */
export function Composer({
    channelLabel,
    members,
    meMemberId,
    placeholder,
    disabled,
    disabledReason,
    onSend,
}: {
    channelLabel: string;
    members: MemberInfo[];
    meMemberId: number;
    placeholder: string;
    disabled?: boolean;
    disabledReason?: string;
    onSend: (body: string) => Promise<string | null>;
}) {
    const [text, setText] = useState('');
    const [caret, setCaret] = useState(0);
    const [error, setError] = useState<string | null>(null);
    const [active, setActive] = useState(0);
    const [dismissed, setDismissed] = useState(false);
    const ref = useRef<HTMLTextAreaElement>(null);

    const mention = dismissed ? null : mentionQuery(text, caret);
    const matches = useMemo(() => {
        if (!mention) {
            return [];
        }

        return members
            .filter((m) => m.id !== meMemberId)
            .filter(
                (m) =>
                    m.handle.toLowerCase().startsWith(mention.query) ||
                    m.name.toLowerCase().includes(mention.query),
            )
            .sort((a, b) => Number(b.kind === 'agent') - Number(a.kind === 'agent'))
            .slice(0, 6);
    }, [mention, members, meMemberId]);

    const resize = () => {
        const el = ref.current;
        if (el) {
            el.style.height = 'auto';
            el.style.height = `${Math.min(el.scrollHeight, 200)}px`;
        }
    };

    const insert = (m: MemberInfo) => {
        if (!mention) {
            return;
        }
        const next = `${text.slice(0, mention.start)}@${m.handle} ${text.slice(caret)}`;
        const pos = mention.start + m.handle.length + 2;
        setText(next);
        setCaret(pos);
        requestAnimationFrame(() => {
            ref.current?.focus();
            ref.current?.setSelectionRange(pos, pos);
            resize();
        });
    };

    const send = async () => {
        const body = text.trim();
        if (!body || disabled) {
            return;
        }
        setText('');
        setError(null);
        requestAnimationFrame(resize);
        const err = await onSend(body);
        if (err) {
            setText(body);
            setError(err);
        }
    };

    const onKeyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
        if (matches.length > 0) {
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                setActive((i) => (i + (e.key === 'ArrowDown' ? 1 : matches.length - 1)) % matches.length);

                return;
            }
            if (e.key === 'Enter' || e.key === 'Tab') {
                e.preventDefault();
                insert(matches[active % matches.length]);

                return;
            }
            if (e.key === 'Escape') {
                e.preventDefault();
                setDismissed(true);

                return;
            }
        }
        if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
            e.preventDefault();
            void send();
        }
    };

    if (disabled) {
        return (
            <div className="sticky bottom-0 mt-auto bg-canvas pb-[max(0.75rem,env(safe-area-inset-bottom))]">
                <p className="rounded-xl border border-line bg-white px-4 py-3 text-sm text-ink-3 dark:bg-card">
                    {disabledReason}
                </p>
            </div>
        );
    }

    return (
        <div className="sticky bottom-0 z-10 mt-auto bg-canvas pt-2 pb-[max(0.75rem,env(safe-area-inset-bottom))]">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    void send();
                }}
                className="relative flex flex-col gap-2 rounded-xl border border-line-strong bg-white px-3.5 py-3 dark:bg-card"
            >
                {matches.length > 0 && (
                    <ul
                        role="listbox"
                        aria-label="Mention suggestions"
                        className="absolute right-0 bottom-full left-0 mb-2 overflow-hidden rounded-xl border border-line-strong bg-white shadow-lg dark:bg-card"
                    >
                        {matches.map((m, i) => (
                            <li key={m.id} role="option" aria-selected={i === active % matches.length}>
                                <button
                                    type="button"
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        insert(m);
                                    }}
                                    className={cn(
                                        'flex min-h-11 w-full items-center gap-2.5 px-3 text-left text-sm',
                                        i === active % matches.length ? 'bg-brand-soft' : 'hover:bg-hover',
                                    )}
                                >
                                    <MemberAvatar member={m} size="sm" />
                                    <span className="font-semibold">{m.name}</span>
                                    <span className="text-ink-3">@{m.handle}</span>
                                    {m.agent && (
                                        <>
                                            <span className="truncate text-xs text-ink-3">{m.agent.role}</span>
                                            <ReachabilityBadge
                                                className="ml-auto shrink-0"
                                                reachability={m.agent.reachability}
                                                lastSeenAt={m.agent.last_seen_at}
                                            />
                                        </>
                                    )}
                                </button>
                            </li>
                        ))}
                    </ul>
                )}
                <label htmlFor="composer" className="text-xs text-ink-3">
                    Message {channelLabel} · type @ to wake an agent
                </label>
                <div className="flex items-end gap-2.5">
                    <textarea
                        id="composer"
                        ref={ref}
                        rows={2}
                        value={text}
                        placeholder={placeholder}
                        onChange={(e) => {
                            setText(e.target.value);
                            setCaret(e.target.selectionStart);
                            setActive(0);
                            setDismissed(false);
                            resize();
                        }}
                        onSelect={(e) => setCaret(e.currentTarget.selectionStart)}
                        onKeyDown={onKeyDown}
                        className="max-h-[200px] min-h-[44px] flex-1 resize-none border-0 bg-transparent text-[15px] text-ink outline-none placeholder:text-ink-4"
                    />
                    <button
                        type="submit"
                        disabled={!text.trim()}
                        className="inline-flex min-h-11 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white shadow-[inset_0_1px_0_rgba(255,255,255,.22),0_6px_18px_-6px_rgba(43,89,255,.65)] hover:bg-brand-hover disabled:opacity-50"
                    >
                        <span className="max-sm:sr-only">Send</span>
                        <SendHorizontal className="size-4 sm:hidden" aria-hidden />
                    </button>
                </div>
                {error && (
                    <p role="alert" className="text-xs text-danger">
                        {error}
                    </p>
                )}
            </form>
        </div>
    );
}
