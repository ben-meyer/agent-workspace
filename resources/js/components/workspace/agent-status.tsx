import { cn } from '@/lib/utils';
import type { AgentStatus, Reachability } from '@/types';

const statusStyles: Record<
    AgentStatus,
    { label: string; cls: string; dot: string }
> = {
    idle: {
        label: 'Idle',
        cls: 'bg-[#EDEFF3] text-ink-3 dark:bg-hover',
        dot: 'bg-ink-4',
    },
    working: {
        label: 'Working',
        cls: 'bg-brand-soft text-brand-hover',
        dot: 'bg-brand animate-pulse',
    },
    blocked: {
        label: 'Blocked',
        cls: 'bg-danger-soft text-danger',
        dot: 'bg-danger',
    },
    waiting: {
        label: 'Waiting on you',
        cls: 'bg-attention-soft text-attention',
        dot: 'bg-attention',
    },
    paused: {
        label: 'Paused',
        cls: 'bg-[#EDEFF3] text-ink-2 dark:bg-hover',
        dot: 'bg-ink-3',
    },
};

export function AgentStatusBadge({
    status,
    className,
}: {
    status: AgentStatus;
    className?: string;
}) {
    const s = statusStyles[status] ?? statusStyles.idle;

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2 py-0.5 text-[11px] font-semibold',
                s.cls,
                className,
            )}
        >
            <span className={cn('size-1.5 rounded-full', s.dot)} />
            {s.label}
        </span>
    );
}

export function ReachabilityBadge({
    reachability,
    lastSeenAt,
    className,
}: {
    reachability: Reachability;
    lastSeenAt?: string | null;
    className?: string;
}) {
    const label =
        reachability === 'reachable'
            ? 'Reachable'
            : reachability === 'last_seen' && lastSeenAt
              ? `Last seen ${timeAgo(lastSeenAt)}`
              : 'Offline';

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 text-xs text-ink-3',
                className,
            )}
        >
            <span
                className={cn(
                    'size-1.5 rounded-full',
                    reachability === 'reachable'
                        ? 'bg-success'
                        : reachability === 'last_seen'
                          ? 'bg-attention'
                          : 'bg-ink-4',
                )}
            />
            {label}
        </span>
    );
}

export function timeAgo(iso: string): string {
    const diff = (Date.now() - new Date(iso).getTime()) / 1000;
    if (diff < 60) return 'just now';
    if (diff < 3600) return `${Math.floor(diff / 60)}m ago`;
    if (diff < 86400) return `${Math.floor(diff / 3600)}h ago`;
    return `${Math.floor(diff / 86400)}d ago`;
}

export function formatClock(iso: string | null): string {
    if (!iso) return '';
    return new Date(iso).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function formatDuration(seconds: number): string {
    if (seconds < 60) return `${seconds}s`;
    const m = Math.floor(seconds / 60);
    const s = seconds % 60;
    return s ? `${m}m ${s}s` : `${m}m`;
}

export function formatCost(micros: number): string {
    return `$${(micros / 1_000_000).toFixed(2)}`;
}
