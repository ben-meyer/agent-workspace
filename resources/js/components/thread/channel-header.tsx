import { router } from '@inertiajs/react';
import { Lock, Users } from 'lucide-react';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import type { ChannelInfo, MemberInfo } from './types';

export function ChannelHeader({
    channel,
    members,
    onOpenMembers,
}: {
    channel: ChannelInfo;
    members: MemberInfo[];
    onOpenMembers: () => void;
}) {
    const dm = channel.kind === 'dm';
    const dmMember = channel.dm_member;

    return (
        <header className="flex flex-wrap items-center gap-4 border-b border-line bg-white px-4 py-4 sm:px-7 dark:bg-canvas">
            <div className="flex min-w-[200px] flex-1 flex-col gap-0.5">
                <h1 className="m-0 flex items-center gap-2 font-display text-xl font-semibold">
                    {dm && dmMember ? (
                        <>
                            <MemberAvatar member={dmMember} size="sm" showStatus />
                            {channel.name}
                        </>
                    ) : (
                        <>
                            #{channel.name}
                            {channel.visibility === 'private' && (
                                <Lock className="size-3.5 text-ink-3" aria-label="Private channel" />
                            )}
                        </>
                    )}
                </h1>
                <span className="text-[13px] text-ink-3">
                    {dm ? (dmMember?.agent?.role ?? 'Direct message') : channel.topic}
                </span>
            </div>
            <div className="flex items-center gap-2 text-[13px] text-ink-3">
                {channel.can_join && (
                    <button
                        type="button"
                        onClick={() => router.post(`/channels/${channel.id}/join`)}
                        className="mr-2 min-h-9 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-hover"
                    >
                        Join channel
                    </button>
                )}
                <button
                    type="button"
                    onClick={onOpenMembers}
                    className="flex min-h-9 items-center gap-2 rounded-lg px-2 hover:bg-hover"
                    aria-label={`${members.length} members. Manage members`}
                >
                    <span className="flex -space-x-1.5">
                        {members.slice(0, 4).map((m) => (
                            <MemberAvatar key={m.id} member={m} size="sm" className="ring-2 ring-white dark:ring-canvas" />
                        ))}
                    </span>
                    <Users className="size-3.5 sm:hidden" aria-hidden />
                    <span>{members.length} members</span>
                </button>
            </div>
        </header>
    );
}
