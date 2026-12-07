import { Link, router } from '@inertiajs/react';
import { Info, MessageSquareReply, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { AgentStatusBadge, formatClock } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import { HandoffCard } from './handoff-card';
import { HeldMessage } from './held-message';
import { RunLine } from './run-line';
import type { MemberInfo, RunInfo, ThreadMessage, WakeNote } from './types';
import { isActive } from './types';

/** Message body with @handles of known members highlighted. */
export function MessageBody({
    text,
    members,
    hideMention,
}: {
    text: string;
    members: Map<number, MemberInfo>;
    hideMention?: string;
}) {
    const handles = new Set([...members.values()].map((m) => m.handle.toLowerCase()));
    let body = text;
    if (hideMention) {
        body = body.replace(new RegExp(`^@${hideMention}\\s+`, 'i'), '');
    }
    const parts = body.split(/((?<![\w@])@[a-z0-9][a-z0-9_.-]*)/gi);

    return (
        <p className="m-0 text-[15px] leading-[1.55] break-words whitespace-pre-wrap">
            {parts.map((part, i) =>
                part.startsWith('@') && handles.has(part.slice(1).replace(/\.$/, '').toLowerCase()) ? (
                    <span key={i} className="font-semibold text-brand">
                        {part}
                    </span>
                ) : (
                    <span key={i}>{part}</span>
                ),
            )}
        </p>
    );
}

export function MessageItem({
    message,
    members,
    channelId,
    meMemberId,
    meUserId,
    canSeePeople,
    run,
    mode,
    activeAgents = [],
    canReply,
    onEdit,
    onDelete,
}: {
    message: ThreadMessage;
    members: Map<number, MemberInfo>;
    channelId: number;
    meMemberId: number;
    meUserId: number;
    canSeePeople: boolean;
    run?: RunInfo | null;
    mode: 'channel' | 'thread';
    activeAgents?: MemberInfo[];
    canReply: boolean;
    onEdit: (id: number, body: string) => Promise<string | null>;
    onDelete: (id: number) => void;
}) {
    const [editing, setEditing] = useState(false);
    const [draft, setDraft] = useState(message.body);
    const [error, setError] = useState<string | null>(null);
    const author = members.get(message.author.id) ?? message.author;
    const info = members.get(message.author.id);
    const isAgent = author.kind === 'agent';
    const mine =
        message.author.id === meMemberId || message.on_behalf_of?.id === meUserId;
    const wakeNotes = ((message.meta?.wake_notes as WakeNote[] | undefined) ?? []).filter((n) => n.note);
    const autoMention = message.meta?.auto_mention as string | undefined;

    if (message.kind === 'handoff') {
        return <HandoffCard message={message} members={members} channelId={channelId} />;
    }

    if (message.kind === 'system' || message.kind === 'summary') {
        return (
            <div className="mx-auto flex max-w-[680px] items-start gap-2 text-[13px] text-ink-3">
                <Info className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                <div className="min-w-0">
                    <span className="font-medium text-ink-2">
                        {message.kind === 'summary' ? 'Summary' : author.name}
                    </span>{' '}
                    <span className="break-words whitespace-pre-wrap">{message.body}</span>
                </div>
            </div>
        );
    }

    const save = async () => {
        const err = await onEdit(message.id, draft);
        if (err) {
            setError(err);
        } else {
            setError(null);
            setEditing(false);
        }
    };

    const threadHref = message.reply_thread_id
        ? `/channels/${channelId}/threads/${message.reply_thread_id}`
        : null;

    return (
        <article
            id={`message-${message.id}`}
            className={cn('group flex gap-3.5', (message.pending || message.failed) && 'opacity-60')}
        >
            <MemberAvatar member={author} size="md" />
            <div className="flex min-w-0 max-w-[680px] flex-1 flex-col gap-1.5">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <span className="text-sm font-semibold">{author.name}</span>
                    {isAgent && (
                        <span className="rounded bg-[#EDEFF3] px-1.5 py-0.5 text-[11px] font-semibold text-ink-2 dark:bg-hover">
                            Agent
                        </span>
                    )}
                    {message.status === 'draft' && (
                        <span className="rounded bg-attention-soft px-1.5 py-0.5 text-[11px] font-semibold text-attention">
                            Draft
                        </span>
                    )}
                    {message.on_behalf_of ? (
                        <span className="text-xs text-ink-3">
                            on behalf of{' '}
                            {canSeePeople ? (
                                <Link
                                    href={`/people/${message.on_behalf_of.id}`}
                                    className="text-brand hover:text-brand-hover"
                                >
                                    {message.on_behalf_of.name}
                                </Link>
                            ) : (
                                message.on_behalf_of.name
                            )}
                        </span>
                    ) : (
                        isAgent &&
                        info?.manager_name && (
                            <span className="text-xs text-ink-3">reports to {info.manager_name}</span>
                        )
                    )}
                    <span className="text-xs text-ink-3">
                        {message.pending ? 'Sending…' : formatClock(message.created_at)}
                        {message.edited_at && ' · edited'}
                    </span>
                    {isAgent && isActive(run) && (
                        <AgentStatusBadge status={run?.status === 'waiting_approval' ? 'waiting' : 'working'} />
                    )}
                    {mine && !message.pending && message.kind === 'text' && !editing && (
                        <span className="ml-auto flex items-center gap-1 opacity-100 lg:opacity-0 lg:transition-opacity lg:group-focus-within:opacity-100 lg:group-hover:opacity-100">
                            <button
                                type="button"
                                aria-label="Edit message"
                                className="rounded p-1 text-ink-3 hover:bg-hover hover:text-ink"
                                onClick={() => {
                                    setDraft(message.body);
                                    setEditing(true);
                                }}
                            >
                                <Pencil className="size-3.5" />
                            </button>
                            <button
                                type="button"
                                aria-label="Delete message"
                                className="rounded p-1 text-ink-3 hover:bg-hover hover:text-danger"
                                onClick={() => {
                                    if (window.confirm('Delete this message?')) {
                                        onDelete(message.id);
                                    }
                                }}
                            >
                                <Trash2 className="size-3.5" />
                            </button>
                        </span>
                    )}
                </div>

                {run && <RunLine run={run} />}

                {message.status === 'held' ? (
                    <HeldMessage message={message} />
                ) : editing ? (
                    <div className="flex flex-col gap-2">
                        <textarea
                            value={draft}
                            onChange={(e) => setDraft(e.target.value)}
                            rows={3}
                            className="w-full resize-y rounded-lg border border-line-strong bg-white p-2.5 text-[15px] outline-none focus:border-brand dark:bg-card"
                            aria-label="Edit message"
                            autoFocus
                        />
                        {error && <p className="text-xs text-danger">{error}</p>}
                        <div className="flex gap-2">
                            <button
                                type="button"
                                onClick={save}
                                className="min-h-8 rounded-lg bg-brand px-3 text-[13px] font-semibold text-white hover:bg-brand-hover"
                            >
                                Save
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    setEditing(false);
                                    setError(null);
                                }}
                                className="min-h-8 rounded-lg border border-line-strong px-3 text-[13px] hover:bg-hover"
                            >
                                Cancel
                            </button>
                        </div>
                    </div>
                ) : (
                    <MessageBody text={message.body} members={members} hideMention={autoMention} />
                )}

                {wakeNotes.map((n, i) => (
                    <p
                        key={i}
                        className={cn(
                            'flex items-center gap-1.5 text-xs',
                            n.outcome === 'no_permission' || n.outcome === 'limit'
                                ? 'text-attention'
                                : 'text-ink-3',
                        )}
                    >
                        <Info className="size-3 shrink-0" aria-hidden />
                        {n.note}
                    </p>
                ))}

                {mode === 'channel' && !message.thread_id && message.status !== 'held' && (
                    <div className="flex items-center gap-3 text-xs">
                        {threadHref ? (
                            <Link href={threadHref} className="flex items-center gap-1.5 font-medium text-brand hover:text-brand-hover">
                                <MessageSquareReply className="size-3.5" aria-hidden />
                                {message.reply_count === 0 ? 'Open thread' : `${message.reply_count} ${message.reply_count === 1 ? 'reply' : 'replies'}`}
                                {activeAgents.length > 0 && (
                                    <span className="ml-1 inline-flex items-center gap-1 rounded-full bg-brand-soft px-2 py-0.5 text-[11px] font-semibold text-brand-hover">
                                        <span className="size-1.5 animate-pulse rounded-full bg-brand" />
                                        {activeAgents.map((a) => a.name).join(', ')} working
                                    </span>
                                )}
                            </Link>
                        ) : (
                            canReply &&
                            message.id > 0 && (
                                <button
                                    type="button"
                                    onClick={() => router.post(`/messages/${message.id}/thread`)}
                                    className="flex items-center gap-1.5 text-ink-3 hover:text-ink lg:opacity-0 lg:group-hover:opacity-100 lg:focus:opacity-100"
                                >
                                    <MessageSquareReply className="size-3.5" aria-hidden />
                                    Reply in thread
                                </button>
                            )
                        )}
                    </div>
                )}
            </div>
        </article>
    );
}
