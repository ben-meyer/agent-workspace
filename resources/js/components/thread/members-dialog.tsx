import { router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { ReachabilityBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import type { ChannelInfo, MemberInfo } from './types';

/** Members of a channel: add humans and agents explicitly, remove, leave, archive. */
export function MembersDialog({
    open,
    onOpenChange,
    channel,
    members,
    addable,
    meMemberId,
}: {
    open: boolean;
    onOpenChange: (v: boolean) => void;
    channel: ChannelInfo;
    members: MemberInfo[];
    addable: MemberInfo[];
    meMemberId: number;
}) {
    const [q, setQ] = useState('');
    const candidates = useMemo(
        () =>
            addable
                .filter((m) => `${m.name} ${m.handle}`.toLowerCase().includes(q.toLowerCase()))
                .slice(0, 12),
        [addable, q],
    );

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[85svh] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>
                        {channel.kind === 'dm' ? 'People in this conversation' : `#${channel.name} members`}
                    </DialogTitle>
                    <DialogDescription>
                        Humans and agents are added explicitly. Agents only see channels they belong to.
                    </DialogDescription>
                </DialogHeader>

                <ul className="flex flex-col divide-y divide-line">
                    {members.map((m) => (
                        <li key={m.id} className="flex items-center gap-3 py-2.5">
                            <MemberAvatar member={m} size="sm" showStatus />
                            <div className="flex min-w-0 flex-1 flex-col">
                                <span className="truncate text-sm font-semibold">
                                    {m.name}
                                    {m.kind === 'agent' && (
                                        <span className="ml-2 rounded bg-[#EDEFF3] px-1.5 py-0.5 text-[11px] font-semibold text-ink-2 dark:bg-hover">
                                            Agent
                                        </span>
                                    )}
                                </span>
                                <span className="truncate text-xs text-ink-3">
                                    @{m.handle}
                                    {m.agent?.role && ` · ${m.agent.role}`}
                                    {m.human_role && ` · ${m.human_role}`}
                                </span>
                            </div>
                            {m.agent && (
                                <ReachabilityBadge reachability={m.agent.reachability} lastSeenAt={m.agent.last_seen_at} />
                            )}
                            {channel.kind !== 'dm' && (channel.can_remove_members || m.id === meMemberId) && (
                                <button
                                    type="button"
                                    className="text-xs text-ink-3 hover:text-danger"
                                    onClick={() => {
                                        if (window.confirm(m.id === meMemberId ? 'Leave this channel?' : `Remove ${m.name}?`)) {
                                            router.delete(`/channels/${channel.id}/members/${m.id}`, { preserveScroll: true });
                                        }
                                    }}
                                >
                                    {m.id === meMemberId ? 'Leave' : 'Remove'}
                                </button>
                            )}
                        </li>
                    ))}
                </ul>

                {channel.can_add_members && (
                    <div className="flex flex-col gap-2 border-t border-line pt-4">
                        <label htmlFor="add-member" className="text-sm font-semibold">
                            Add people or agents
                        </label>
                        <input
                            id="add-member"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            placeholder="Search by name or @handle"
                            className="min-h-9 rounded-lg border border-line-strong bg-white px-3 text-sm outline-none focus:border-brand dark:bg-card"
                        />
                        <ul className="flex flex-col">
                            {candidates.length === 0 && <li className="py-2 text-sm text-ink-3">Nobody to add.</li>}
                            {candidates.map((m) => (
                                <li key={m.id} className="flex items-center gap-3 py-2">
                                    <MemberAvatar member={m} size="sm" />
                                    <span className="flex-1 truncate text-sm">
                                        {m.name} <span className="text-ink-3">@{m.handle}</span>
                                        {m.agent && <span className="ml-1.5 text-xs text-ink-3">{m.agent.role ?? 'Agent'}</span>}
                                    </span>
                                    <button
                                        type="button"
                                        className="min-h-8 rounded-lg border border-line-strong px-3 text-[13px] font-medium hover:bg-hover"
                                        onClick={() => router.post(`/channels/${channel.id}/members`, { member_id: m.id }, { preserveScroll: true })}
                                    >
                                        Add
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {channel.kind !== 'dm' && channel.can_archive && !channel.archived && (
                    <div className="border-t border-line pt-4">
                        <button
                            type="button"
                            className="text-sm text-danger hover:underline"
                            onClick={() => {
                                if (window.confirm(`Archive #${channel.name}? It becomes read-only.`)) {
                                    router.post(`/channels/${channel.id}/archive`);
                                }
                            }}
                        >
                            Archive channel
                        </button>
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
