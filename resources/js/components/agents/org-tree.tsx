import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { AgentStatusBadge, ReachabilityBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import type { MemberCard } from '@/types';
import type { OrgNode } from './types';

export type TreeNode = OrgNode & { children: TreeNode[] };

const LINE = 'bg-[#CDD2DB] dark:bg-line-strong';

export function buildTree(nodes: OrgNode[]): TreeNode[] {
    const byMember = new Map<number, TreeNode>();
    nodes.forEach((n) => byMember.set(n.member.id, { ...n, children: [] }));
    const roots: TreeNode[] = [];
    byMember.forEach((n) => {
        const parent = n.parent_member_id ? byMember.get(n.parent_member_id) : undefined;
        (parent ? parent.children : roots).push(n);
    });

    return roots;
}

export function descendantMemberIds(node: TreeNode): number[] {
    return node.children.flatMap((c) => [c.member.id, ...descendantMemberIds(c)]);
}

export function kindLine(n: OrgNode): string {
    if (n.scope === 'personal') return `Personal · for ${n.principal_name ?? '—'}`;

    return `${n.role ?? 'Agent'} · ${n.type === 'native' ? 'Native' : 'External'}`;
}

type DragApi = {
    enabled: boolean;
    draggingId: number | null;
    setDragging: (id: number | null) => void;
    canDrop: (targetMemberId: number) => boolean;
    onDrop: (targetMemberId: number) => void;
};

/** Org chart branch: a card, then its reports joined by connector lines. */
export function OrgBranch({
    node,
    drag,
    selectedId,
    onSelect,
    onResume,
}: {
    node: TreeNode;
    drag: DragApi;
    selectedId: number | null;
    onSelect: (id: number) => void;
    onResume?: (id: number) => void;
}) {
    return (
        <div className="flex flex-col items-center">
            <AgentCard node={node} drag={drag} selected={selectedId === node.id} onSelect={onSelect} onResume={onResume} />
            {node.children.length > 0 && (
                <>
                    <span className={cn('h-6 w-0.5', LINE)} />
                    <div className="flex items-start">
                        {node.children.map((child, i) => (
                            <div key={child.id} className="relative flex flex-col items-center px-3 pt-6">
                                {node.children.length > 1 && i > 0 && (
                                    <span className={cn('absolute top-0 left-0 h-0.5 w-1/2', LINE)} />
                                )}
                                {node.children.length > 1 && i < node.children.length - 1 && (
                                    <span className={cn('absolute top-0 right-0 h-0.5 w-1/2', LINE)} />
                                )}
                                <span className={cn('absolute top-0 left-1/2 h-6 w-0.5 -translate-x-1/2', LINE)} />
                                <OrgBranch
                                    node={child}
                                    drag={drag}
                                    selectedId={selectedId}
                                    onSelect={onSelect}
                                    onResume={onResume}
                                />
                            </div>
                        ))}
                    </div>
                </>
            )}
        </div>
    );
}

function AgentCard({
    node,
    drag,
    selected,
    onSelect,
    onResume,
}: {
    node: TreeNode;
    drag: DragApi;
    selected: boolean;
    onSelect: (id: number) => void;
    onResume?: (id: number) => void;
}) {
    const [over, setOver] = useState(false);
    const movable = drag.enabled && node.scope !== 'personal';
    const droppable = drag.enabled && node.scope !== 'personal';
    const valid = drag.draggingId !== null && drag.canDrop(node.member.id);
    const pct = Math.min(100, Math.round(node.budget_ratio * 100));

    return (
        <div
            draggable={movable}
            onDragStart={(e) => {
                e.dataTransfer.setData('text/plain', String(node.id));
                e.dataTransfer.effectAllowed = 'move';
                drag.setDragging(node.id);
            }}
            onDragEnd={() => {
                drag.setDragging(null);
                setOver(false);
            }}
            onDragOver={(e) => {
                if (droppable && valid) {
                    e.preventDefault();
                    setOver(true);
                }
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => {
                e.preventDefault();
                setOver(false);
                if (droppable && valid) drag.onDrop(node.member.id);
            }}
            data-testid={`agent-card-${node.id}`}
            className={cn(
                'relative flex w-[200px] flex-col gap-2 rounded-xl border bg-white p-3 text-left dark:bg-card',
                movable && 'cursor-grab active:cursor-grabbing',
                selected ? 'border-brand ring-2 ring-brand' : 'border-line',
                drag.draggingId === node.id && 'opacity-50',
                over && 'border-brand ring-2 ring-brand/40',
                drag.draggingId !== null && droppable && !valid && drag.draggingId !== node.id && 'opacity-60',
            )}
        >
            <div className="flex items-center gap-2.5">
                <MemberAvatar member={{ ...node.member, agent: node.member.agent && { ...node.member.agent, status: node.status } }} showStatus />
                <div className="flex min-w-0 flex-col gap-0.5">
                    <Link
                        href={`/agents/${node.id}`}
                        className="truncate text-sm font-semibold text-ink no-underline hover:text-brand"
                        draggable={false}
                    >
                        {node.member.name}
                    </Link>
                    <button
                        type="button"
                        onClick={() => onSelect(node.id)}
                        className="truncate text-left text-xs text-ink-3"
                        aria-label={`Show details for ${node.member.name}`}
                    >
                        {kindLine(node)}
                    </button>
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <AgentStatusBadge status={node.status} />
                {node.type === 'external' && (
                    <ReachabilityBadge reachability={node.reachability} lastSeenAt={node.last_seen_at} />
                )}
            </div>
            <div className="flex items-center gap-2" title={`Budget used this month: ${pct}%`}>
                <div className="h-1 flex-1 overflow-hidden rounded-full bg-[#E6E9EF] dark:bg-hover">
                    <div
                        className={cn('h-full rounded-full', node.budget_ratio >= 1 ? 'bg-danger' : node.budget_ratio >= 0.8 ? 'bg-attention' : 'bg-brand')}
                        style={{ width: `${pct}%` }}
                    />
                </div>
                <span className="text-[11px] text-ink-3 tabular-nums">{pct}%</span>
            </div>
            {node.pending_approvals > 0 && (
                <Link
                    href="/inbox"
                    draggable={false}
                    className="inline-flex w-fit items-center gap-1 rounded-full bg-attention-soft px-2 py-0.5 text-[11px] font-semibold text-attention-ink no-underline"
                >
                    {node.pending_approvals} waiting on you
                </Link>
            )}
            {node.status === 'paused' && (
                <div className="flex items-center gap-2 text-[11px] text-ink-3">
                    <span className="truncate">{node.paused_reason ?? 'Paused'}</span>
                    {onResume && (
                        <button
                            type="button"
                            onClick={() => onResume(node.id)}
                            className="ml-auto rounded-md bg-brand px-2 py-1 text-[11px] font-semibold text-white"
                        >
                            Resume
                        </button>
                    )}
                </div>
            )}
        </div>
    );
}

/** Ben, the root of the chart. A drop target for "report directly to Ben". */
export function OwnerCard({
    owner,
    drag,
    ownerMemberId,
}: {
    owner: MemberCard;
    drag: DragApi;
    ownerMemberId: number;
}) {
    const [over, setOver] = useState(false);
    const valid = drag.draggingId !== null && drag.canDrop(ownerMemberId);

    return (
        <div
            onDragOver={(e) => {
                if (drag.enabled && valid) {
                    e.preventDefault();
                    setOver(true);
                }
            }}
            onDragLeave={() => setOver(false)}
            onDrop={(e) => {
                e.preventDefault();
                setOver(false);
                if (drag.enabled && valid) drag.onDrop(ownerMemberId);
            }}
            data-testid="owner-card"
            className={cn(
                'flex w-[200px] items-center gap-2.5 rounded-xl border border-line bg-white p-3 dark:bg-card',
                over && 'border-brand ring-2 ring-brand/40',
            )}
        >
            <MemberAvatar member={owner} />
            <div className="flex min-w-0 flex-col gap-0.5">
                <span className="truncate text-sm font-semibold">{owner.name}</span>
                <span className="text-xs text-ink-3">Owner</span>
            </div>
        </div>
    );
}

export type { DragApi };
