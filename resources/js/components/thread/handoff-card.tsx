import { Link } from '@inertiajs/react';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import type { HandoffMeta, MemberInfo, ThreadMessage } from './types';

/** "Scout handed off to Atlas: …" with origin and depth (spec: hand-off card). */
export function HandoffCard({
    message,
    members,
    channelId,
}: {
    message: ThreadMessage;
    members: Map<number, MemberInfo>;
    channelId: number;
}) {
    const meta = message.meta as HandoffMeta;
    const from = members.get(meta.from_member_id ?? message.author.id) ?? message.author;
    const to = meta.to_member_id ? members.get(meta.to_member_id) : undefined;
    const origin = meta.origin_excerpt;
    const depth = meta.depth;

    return (
        <div className="ml-[50px] flex max-w-[640px] items-center gap-3 rounded-[10px] border border-line bg-white px-3.5 py-3 dark:bg-card">
            {to && <MemberAvatar member={to} size="sm" />}
            <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                <span className="text-sm">
                    <strong>{from.name}</strong> handed off to{' '}
                    <strong>{to?.name ?? 'another agent'}</strong>: {message.body}
                </span>
                <span className="text-xs text-ink-3">
                    {origin ? `From “${origin.length > 70 ? origin.slice(0, 70) + '…' : origin}”` : 'From the originating request'}
                    {depth !== undefined && ` · depth ${depth} of 4`}
                    {meta.side_thread_id && (
                        <>
                            {' · '}
                            <Link
                                href={`/channels/${channelId}/threads/${meta.side_thread_id}`}
                                className="text-brand hover:text-brand-hover"
                            >
                                open side thread
                            </Link>
                        </>
                    )}
                </span>
            </div>
        </div>
    );
}
