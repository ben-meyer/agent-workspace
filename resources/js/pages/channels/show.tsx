import { Head, Link, router, usePage } from '@inertiajs/react';
import { ArrowLeft, PanelRight } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ChannelHeader } from '@/components/thread/channel-header';
import { Composer } from '@/components/thread/composer';
import { jsonRequest } from '@/components/thread/api';
import { MembersDialog } from '@/components/thread/members-dialog';
import { MessageBody, MessageItem } from '@/components/thread/message-item';
import { RunLine } from '@/components/thread/run-line';
import { RunPanel } from '@/components/thread/run-panel';
import type {
    ChannelInfo,
    FocusRun,
    MemberInfo,
    RunInfo,
    ThreadInfo,
    ThreadMessage,
} from '@/components/thread/types';
import { isActive } from '@/components/thread/types';
import { AgentStatusBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { useChannelLive } from '@/hooks/use-channel-live';
import { cn } from '@/lib/utils';

type Props = {
    channel: ChannelInfo;
    members: MemberInfo[];
    addable: MemberInfo[];
    thread: ThreadInfo | null;
    messages: ThreadMessage[];
    runs: RunInfo[];
    active_threads: Record<string, number[]>;
    focus_run: FocusRun | null;
    me: { member_id: number; user_id: number };
};

export default function ChannelShow(props: Props) {
    // Remount per channel/thread so local live state never leaks between conversations.
    return <ThreadScreen key={`${props.channel.id}-${props.thread?.id ?? 0}`} {...props} />;
}

function upsert(list: ThreadMessage[], m: ThreadMessage): ThreadMessage[] {
    const i = list.findIndex((x) => x.id === m.id);
    if (i >= 0) {
        const next = list.slice();
        next[i] = { ...next[i], ...m, pending: false };

        return next;
    }
    const real = list.filter((x) => !x.pending);
    const pending = list.filter((x) => x.pending);

    return [...real, m, ...pending];
}

function ThreadScreen({ channel, members, addable, thread, messages: initial, runs: initialRuns, active_threads, focus_run, me }: Props) {
    const { auth } = usePage().props;
    const [messages, setMessages] = useState<ThreadMessage[]>(initial);
    const [runs, setRuns] = useState<Record<number, RunInfo>>(() => Object.fromEntries(initialRuns.map((r) => [r.id, r])));
    const [streams, setStreams] = useState<Record<number, string>>({});
    const [membersOpen, setMembersOpen] = useState(false);
    const [panelOpen, setPanelOpen] = useState(false);
    const seq = useRef(0);
    const bottomRef = useRef<HTMLDivElement>(null);
    const timers = useRef<Record<string, ReturnType<typeof setTimeout>>>({});

    useEffect(() => setMessages(initial), [initial]);
    useEffect(() => setRuns(Object.fromEntries(initialRuns.map((r) => [r.id, r]))), [initialRuns]);

    const membersMap = useMemo(() => new Map(members.map((m) => [m.id, m])), [members]);
    const byAgentId = useMemo(() => new Map(members.filter((m) => m.agent).map((m) => [m.agent!.id, m])), [members]);
    const meCard = membersMap.get(me.member_id);
    const canSeePeople = auth.role !== 'guest';

    const later = useCallback((key: string, ms: number, fn: () => void) => {
        clearTimeout(timers.current[key]);
        timers.current[key] = setTimeout(fn, ms);
    }, []);
    useEffect(() => {
        const t = timers.current;

        return () => Object.values(t).forEach(clearTimeout);
    }, []);

    const nearBottom = () => window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 240;
    const scrollDown = useCallback((smooth = true) => {
        requestAnimationFrame(() => bottomRef.current?.scrollIntoView({ block: 'end', behavior: smooth ? 'smooth' : 'auto' }));
    }, []);
    useEffect(() => scrollDown(false), [scrollDown]);

    const markRead = useCallback(() => {
        if (!channel.is_member) {
            return;
        }
        later('read', 1500, () => {
            void jsonRequest('POST', `/channels/${channel.id}/read`).then(() => router.reload({ only: ['workspace'] }));
        });
    }, [channel.id, channel.is_member, later]);

    useChannelLive(channel.id, {
        onPosted: (m) => {
            const stick = nearBottom() || m.author.id === me.member_id;
            if (m.run) {
                const run = m.run as RunInfo;
                setRuns((r) => ({ ...r, [run.id]: { ...r[run.id], ...run, thread_id: m.thread_id } }));
                setStreams(({ [run.id]: _drop, ...rest }) => rest);
            }
            if (thread ? m.thread_id === thread.id : m.thread_id === null) {
                setMessages((list) => upsert(list, m));
                if (stick) {
                    scrollDown();
                }
            } else if (!thread && m.thread_id !== null) {
                setMessages((list) =>
                    list.map((x) =>
                        x.reply_thread_id === m.thread_id ? { ...x, reply_count: x.reply_count + 1 } : x,
                    ),
                );
                // A reply under a message we show no thread for yet: fetch the fresh list.
                later('refresh', 400, () => router.reload({ only: ['messages', 'active_threads'] }));
            }
            if (m.author.id !== me.member_id) {
                markRead();
            }
        },
        onUpdated: (m) => {
            if (m.meta?.deleted) {
                setMessages((list) => list.filter((x) => x.id !== m.id));
                if (!thread && m.thread_id) {
                    later('refresh', 400, () => router.reload({ only: ['messages'] }));
                }

                return;
            }
            setMessages((list) => (list.some((x) => x.id === m.id) ? upsert(list, m) : list));
        },
        onDelta: (e) => {
            if (thread && e.threadId === thread.id) {
                if (nearBottom()) {
                    scrollDown(false);
                }
                setStreams((s) => ({ ...s, [e.runId]: (s[e.runId] ?? '') + e.delta }));
            }
        },
        onRun: ({ run }) => {
            if (!thread) {
                later('active', 500, () => router.reload({ only: ['active_threads'] }));

                return;
            }
            if (run.thread_id !== thread.id) {
                return;
            }
            const prev = runs[run.id];
            setRuns((r) => ({ ...r, [run.id]: { ...r[run.id], ...run } }));
            if (!isActive(run)) {
                setStreams(({ [run.id]: _drop, ...rest }) => rest);
            }
            if (!prev || prev.status !== run.status) {
                later('focus', 300, () => router.reload({ only: ['focus_run', 'thread'] }));
            }
        },
    });

    const send = async (body: string): Promise<string | null> => {
        const tempId = -(++seq.current);
        const now = new Date().toISOString();
        const optimistic: ThreadMessage = {
            id: tempId,
            channel_id: channel.id,
            thread_id: thread?.id ?? null,
            kind: 'text',
            status: 'sent',
            body,
            meta: {},
            author: meCard ?? (auth.member as ThreadMessage['author']),
            on_behalf_of: null,
            run: null,
            reply_thread_id: null,
            reply_count: 0,
            edited_at: null,
            created_at: now,
            pending: true,
        };
        setMessages((l) => [...l, optimistic]);
        scrollDown();
        const res = await jsonRequest<{ message: ThreadMessage }>('POST', `/channels/${channel.id}/messages`, {
            body,
            thread_id: thread?.id ?? null,
        });
        setMessages((l) => l.filter((x) => x.id !== tempId));
        if (!res.ok) {
            return res.error;
        }
        setMessages((l) => upsert(l, res.data.message));
        if (res.data.message.reply_thread_id && !thread) {
            later('active', 600, () => router.reload({ only: ['active_threads'] }));
        }

        return null;
    };

    const edit = async (id: number, body: string): Promise<string | null> => {
        const res = await jsonRequest<{ message: ThreadMessage }>('PATCH', `/messages/${id}`, { body });
        if (!res.ok) {
            return res.error;
        }
        setMessages((l) => upsert(l, res.data.message));

        return null;
    };

    const remove = async (id: number) => {
        const res = await jsonRequest('DELETE', `/messages/${id}`);
        if (res.ok) {
            setMessages((l) => l.filter((x) => x.id !== id));
        }
    };

    // Runs without a posted message yet: active ones stream into a typing bubble, failed ones stay visible.
    const referenced = new Set(messages.map((m) => m.run?.id).filter(Boolean));
    const orphanRuns = Object.values(runs)
        .filter((r) => !referenced.has(r.id) && (isActive(r) || ['failed', 'stopped', 'breached'].includes(r.status)))
        .sort((a, b) => a.id - b.id);

    const liveFocus = thread && focus_run ? runs[focus_run.id] : undefined;
    const title = channel.kind === 'dm' ? channel.name : `#${channel.name}`;
    const showAside = !!thread && !!focus_run;

    return (
        <>
            <Head title={title} />
            <ChannelHeader channel={channel} members={members} onOpenMembers={() => setMembersOpen(true)} />

            <div className="flex min-h-0 flex-1 flex-col lg:flex-row">
                <section aria-label={thread ? 'Thread' : 'Messages'} className="flex min-w-0 flex-1 flex-col gap-[26px] px-4 pt-6 sm:px-7">
                    {thread && (
                        <div className="-mb-2 flex items-center gap-3 text-[13px]">
                            <Link href={`/channels/${channel.id}`} className="flex items-center gap-1.5 text-ink-3 hover:text-ink">
                                <ArrowLeft className="size-3.5" aria-hidden />
                                {title}
                            </Link>
                            <span className="text-ink-4">/</span>
                            <span className="font-semibold">{thread.is_side_thread ? 'Side thread' : 'Thread'}</span>
                            {showAside && (
                                <button
                                    type="button"
                                    onClick={() => setPanelOpen((v) => !v)}
                                    aria-expanded={panelOpen}
                                    className="ml-auto flex min-h-8 items-center gap-1.5 rounded-lg border border-line-strong px-3 font-medium hover:bg-hover lg:hidden"
                                >
                                    <PanelRight className="size-3.5" aria-hidden />
                                    Run
                                </button>
                            )}
                        </div>
                    )}

                    {thread?.paused_at && (
                        <div role="status" className="flex flex-wrap items-center gap-3 rounded-[10px] border border-attention-line bg-attention-soft px-4 py-3 text-sm text-attention-ink">
                            <div className="min-w-0 flex-1">
                                <strong>Thread paused.</strong> {thread.paused_reason}
                            </div>
                            <button
                                type="button"
                                onClick={() => router.post(`/threads/${thread.id}/resume`, {}, { preserveScroll: true })}
                                className="min-h-9 rounded-lg bg-attention px-4 text-[13px] font-semibold text-white hover:opacity-90"
                            >
                                Resume
                            </button>
                        </div>
                    )}

                    {channel.archived && (
                        <p className="rounded-[10px] border border-line bg-white px-4 py-3 text-sm text-ink-3 dark:bg-card">
                            This channel is archived and read-only.
                        </p>
                    )}

                    {messages.length === 0 && orphanRuns.length === 0 && (
                        <p className="py-10 text-center text-sm text-ink-3">
                            {thread ? 'No replies yet.' : 'No messages yet. Say hello, or @mention an agent to get started.'}
                        </p>
                    )}

                    {messages.map((m) => {
                        const run = m.run ? ({ ...m.run, ...runs[m.run.id] } as RunInfo) : null;
                        const activeAgents = (active_threads[String(m.reply_thread_id)] ?? [])
                            .map((id) => membersMap.get(id))
                            .filter((x): x is MemberInfo => !!x);

                        return (
                            <MessageItem
                                key={m.id}
                                message={m}
                                members={membersMap}
                                channelId={channel.id}
                                meMemberId={me.member_id}
                                meUserId={me.user_id}
                                canSeePeople={canSeePeople}
                                run={run}
                                mode={thread ? 'thread' : 'channel'}
                                activeAgents={activeAgents}
                                canReply={channel.can_post}
                                onEdit={edit}
                                onDelete={remove}
                            />
                        );
                    })}

                    {orphanRuns.map((run) => {
                        const agent = byAgentId.get(run.agent_id);
                        if (!agent) {
                            return null;
                        }
                        const text = streams[run.id];

                        return (
                            <article key={`run-${run.id}`} className="flex gap-3.5">
                                <MemberAvatar member={agent} size="md" />
                                <div className="flex min-w-0 max-w-[680px] flex-1 flex-col gap-2">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="text-sm font-semibold">{agent.name}</span>
                                        <span className="rounded bg-[#EDEFF3] px-1.5 py-0.5 text-[11px] font-semibold text-ink-2 dark:bg-hover">
                                            Agent
                                        </span>
                                        {agent.manager_name && <span className="text-xs text-ink-3">reports to {agent.manager_name}</span>}
                                        {isActive(run) && <AgentStatusBadge status={run.status === 'waiting_approval' ? 'waiting' : 'working'} />}
                                    </div>
                                    <RunLine run={run} />
                                    {text ? (
                                        <div>
                                            <MessageBody text={text} members={membersMap} />
                                            <span className="ml-0.5 inline-block h-4 w-0.5 animate-pulse bg-brand align-[-2px]" aria-label="Typing" />
                                        </div>
                                    ) : (
                                        isActive(run) && <span className="text-[13px] text-ink-3">Thinking…</span>
                                    )}
                                </div>
                            </article>
                        );
                    })}

                    <div ref={bottomRef} aria-hidden />

                    <Composer
                        channelLabel={title}
                        members={members}
                        meMemberId={me.member_id}
                        placeholder={thread ? 'Reply…' : 'Write a message…'}
                        disabled={!channel.can_post}
                        disabledReason={
                            channel.archived
                                ? 'This channel is archived.'
                                : channel.can_join
                                  ? 'Join this channel to take part in the conversation.'
                                  : 'You are not a member of this channel.'
                        }
                        onSend={send}
                    />
                </section>

                {showAside && focus_run && (
                    <div className={cn('max-lg:order-first lg:block', panelOpen ? 'block' : 'hidden')}>
                        <RunPanel focus={focus_run} live={liveFocus} />
                    </div>
                )}
            </div>

            <MembersDialog
                open={membersOpen}
                onOpenChange={setMembersOpen}
                channel={channel}
                members={members}
                addable={addable}
                meMemberId={me.member_id}
            />
        </>
    );
}
