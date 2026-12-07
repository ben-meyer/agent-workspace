import { cn } from '@/lib/utils';
import type { AgentStatus, MemberCard } from '@/types';

const sizes = {
    xs: 'size-5 text-[10px] rounded-[6px]',
    sm: 'size-7 text-[11px] rounded-lg',
    md: 'size-9 text-[13px] rounded-[10px]',
    lg: 'size-12 text-base rounded-xl',
} as const;

export const statusColor: Record<AgentStatus, string> = {
    idle: 'bg-ink-4',
    working: 'bg-brand',
    blocked: 'bg-danger',
    waiting: 'bg-attention',
    paused: 'bg-ink-3',
};

/**
 * Avatar for any member. Humans are round, agents are rounded squares (as in the designs),
 * with an optional live status dot for agents.
 */
export function MemberAvatar({
    member,
    size = 'md',
    showStatus = false,
    className,
}: {
    member: Pick<
        MemberCard,
        'initials' | 'avatar_color' | 'avatar_url' | 'name' | 'kind' | 'agent'
    >;
    size?: keyof typeof sizes;
    showStatus?: boolean;
    className?: string;
}) {
    const isAgent = member.kind === 'agent';

    return (
        <span className={cn('relative inline-flex shrink-0', className)}>
            {member.avatar_url ? (
                <img
                    src={member.avatar_url}
                    alt=""
                    className={cn(
                        sizes[size],
                        'object-cover',
                        !isAgent && 'rounded-full',
                    )}
                />
            ) : (
                <span
                    aria-hidden
                    className={cn(
                        sizes[size],
                        'flex items-center justify-center font-semibold text-white',
                        !isAgent && 'rounded-full',
                    )}
                    style={{ backgroundColor: member.avatar_color }}
                >
                    {member.initials}
                </span>
            )}
            {showStatus && member.agent && (
                <span
                    className={cn(
                        'absolute -right-0.5 -bottom-0.5 size-2.5 rounded-full ring-2 ring-white dark:ring-canvas',
                        statusColor[member.agent.status],
                        member.agent.status === 'working' && 'animate-pulse',
                    )}
                    aria-label={member.agent.status}
                />
            )}
            <span className="sr-only">{member.name}</span>
        </span>
    );
}
