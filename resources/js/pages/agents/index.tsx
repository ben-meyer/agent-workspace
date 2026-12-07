import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { OrgBranch, OwnerCard, buildTree, descendantMemberIds, kindLine } from '@/components/agents/org-tree';
import type { DragApi, TreeNode } from '@/components/agents/org-tree';
import type { ManagerOption, OrgNode } from '@/components/agents/types';
import { Field, Pill, inputCls } from '@/components/agents/ui';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { AgentStatusBadge, ReachabilityBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { Meter } from '@/components/workspace/meter';
import { PageHeader } from '@/components/workspace/page-header';
import type { AgentStatus, MemberCard, Reachability } from '@/types';

type Props = {
    owner: MemberCard | null;
    agents: OrgNode[];
    can: { manage: boolean };
    manager_options: ManagerOption[];
};

export default function AgentsIndex({ owner, agents, can, manager_options }: Props) {
    const { auth } = usePage().props;
    const [live, setLive] = useState<Record<number, { status: AgentStatus; reachability: Reachability }>>({});
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [draggingId, setDraggingId] = useState<number | null>(null);
    const [connectOpen, setConnectOpen] = useState(false);

    useEcho<{ agent_id: number; status: AgentStatus; reachability: Reachability }>('workspace', '.agent.status', (e) => {
        setLive((prev) => ({ ...prev, [e.agent_id]: { status: e.status, reachability: e.reachability } }));
    });

    const nodes = useMemo(
        () => agents.map((a) => ({ ...a, ...(live[a.id] ?? {}) }) as OrgNode),
        [agents, live],
    );
    const tree = useMemo(() => buildTree(nodes), [nodes]);
    const byId = useMemo(() => new Map(nodes.map((n) => [n.id, n])), [nodes]);
    const flat = useMemo(() => {
        const out = new Map<number, TreeNode>();
        const walk = (n: TreeNode) => {
            out.set(n.id, n);
            n.children.forEach(walk);
        };
        tree.forEach(walk);

        return out;
    }, [tree]);

    const ownerMemberId = owner?.id ?? 0;
    const dragged = draggingId ? flat.get(draggingId) : undefined;

    const drag: DragApi = {
        enabled: can.manage,
        draggingId,
        setDragging: setDraggingId,
        canDrop: (targetMemberId) => {
            if (!dragged) return false;
            if (targetMemberId === dragged.member.id) return false;
            if (descendantMemberIds(dragged).includes(targetMemberId)) return false;
            // Dropping on the current manager is a no-op.
            const current = dragged.parent_member_id ?? ownerMemberId;

            return targetMemberId !== current;
        },
        onDrop: (targetMemberId) => {
            if (!dragged) return;
            router.patch(
                `/agents/${dragged.id}/manager`,
                { manager_member_id: targetMemberId },
                {
                    preserveScroll: true,
                    onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not move that agent.'),
                },
            );
            setDraggingId(null);
        },
    };

    const resume = (id: number) => router.post(`/agents/${id}/resume`, {}, { preserveScroll: true });
    const selected = selectedId ? byId.get(selectedId) : undefined;
    const nativeCount = nodes.filter((n) => n.type === 'native').length;

    return (
        <>
            <Head title="Agents" />
            <PageHeader
                title="Agents"
                subtitle={`${nodes.length} agent${nodes.length === 1 ? '' : 's'}, ${nativeCount} native${can.manage ? ' · drag a card onto another to change its manager' : ''}`}
                actions={
                    <>
                        {can.manage && (
                            <Button variant="outline" className="h-10" onClick={() => setConnectOpen(true)}>
                                Connect external agent
                            </Button>
                        )}
                        {auth.can_build_agents && (
                            <Button asChild className="h-10 shadow-[inset_0_1px_0_rgba(255,255,255,.22),0_6px_18px_-6px_rgba(43,89,255,.65)]">
                                <Link href="/agents/create">
                                    <Plus /> New native agent
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />
            <div className="flex min-h-0 flex-1 flex-wrap">
                <section aria-label="Org chart" className="min-w-0 flex-[999_1_560px] overflow-x-auto px-6 py-10">
                    <div className="mx-auto flex w-max min-w-full flex-col items-center">
                        {owner && <OwnerCard owner={owner} drag={drag} ownerMemberId={ownerMemberId} />}
                        {tree.length > 0 ? (
                            <>
                                <span className="h-6 w-0.5 bg-[#CDD2DB] dark:bg-line-strong" />
                                <div className="flex items-start">
                                    {tree.map((root, i) => (
                                        <div key={root.id} className="relative flex flex-col items-center px-3 pt-6">
                                            {tree.length > 1 && i > 0 && <span className="absolute top-0 left-0 h-0.5 w-1/2 bg-[#CDD2DB] dark:bg-line-strong" />}
                                            {tree.length > 1 && i < tree.length - 1 && <span className="absolute top-0 right-0 h-0.5 w-1/2 bg-[#CDD2DB] dark:bg-line-strong" />}
                                            <span className="absolute top-0 left-1/2 h-6 w-0.5 -translate-x-1/2 bg-[#CDD2DB] dark:bg-line-strong" />
                                            <OrgBranch node={root} drag={drag} selectedId={selectedId} onSelect={setSelectedId} onResume={can.manage ? resume : undefined} />
                                        </div>
                                    ))}
                                </div>
                            </>
                        ) : (
                            <p className="mt-8 text-sm text-ink-3">No agents yet.</p>
                        )}
                    </div>
                </section>

                <aside
                    aria-label={selected ? selected.member.name : 'Agent details'}
                    className="flex max-w-[340px] flex-[1_1_300px] flex-col gap-5 border-l border-line bg-white p-6 dark:bg-canvas"
                >
                    {selected ? (
                        <SidePanel node={selected} manage={can.manage} onResume={resume} />
                    ) : (
                        <p className="text-sm text-ink-3">
                            Select an agent to see who it reports to, whether it is reachable and how much of its budget is used.
                        </p>
                    )}
                </aside>
            </div>
            {can.manage && (
                <ConnectDialog open={connectOpen} onOpenChange={setConnectOpen} managers={manager_options} />
            )}
        </>
    );
}

function SidePanel({ node, manage, onResume }: { node: OrgNode; manage: boolean; onResume: (id: number) => void }) {
    return (
        <>
            <div className="flex items-center gap-3">
                <MemberAvatar member={node.member} size="lg" />
                <div className="flex min-w-0 flex-col gap-0.5">
                    <h2 className="truncate font-display text-lg font-semibold">{node.member.name}</h2>
                    <span className="text-[13px] text-ink-3">{kindLine(node)}</span>
                </div>
            </div>
            <dl className="m-0 grid grid-cols-[auto_1fr] gap-x-4 gap-y-2.5 text-[13px]">
                <dt className="text-ink-3">Status</dt>
                <dd className="m-0"><AgentStatusBadge status={node.status} /></dd>
                {node.type === 'external' && (
                    <>
                        <dt className="text-ink-3">Reachability</dt>
                        <dd className="m-0"><ReachabilityBadge reachability={node.reachability} lastSeenAt={node.last_seen_at} /></dd>
                    </>
                )}
                <dt className="text-ink-3">Reports to</dt>
                <dd className="m-0">{node.manager_name ?? 'Ben'}</dd>
                {node.type === 'external' && (
                    <>
                        <dt className="text-ink-3">Asks before acting</dt>
                        <dd className="m-0">{node.asks_for_approval ? <Pill tone="brand">Yes</Pill> : <span className="text-ink-3">Not by default</span>}</dd>
                        <dt className="text-ink-3">Tools it says it has</dt>
                        <dd className="m-0">{node.declared_tools_count}</dd>
                    </>
                )}
            </dl>
            <Meter label="Runs this month" value={node.runs} max={node.run_limit} />
            {node.status === 'paused' && (
                <div className="flex flex-col gap-2 rounded-lg border border-attention-line bg-attention-soft p-3 text-[13px] text-attention-ink">
                    <span>{node.paused_reason ?? 'This agent is paused.'}</span>
                    {manage && (
                        <Button size="sm" className="w-fit" onClick={() => onResume(node.id)}>
                            Resume
                        </Button>
                    )}
                </div>
            )}
            <div className="mt-auto flex gap-2.5">
                <Button asChild variant="outline" className="flex-1">
                    <Link href={`/agents/${node.id}`}>Open profile</Link>
                </Button>
            </div>
        </>
    );
}

function ConnectDialog({ open, onOpenChange, managers }: { open: boolean; onOpenChange: (o: boolean) => void; managers: ManagerOption[] }) {
    const form = useForm({ name: '', handle: '', role: '', manager_member_id: managers[0]?.member_id ?? '' });
    const slug = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 32);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-md">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post('/agents/external');
                    }}
                    className="flex flex-col gap-4"
                >
                    <DialogHeader>
                        <DialogTitle className="font-display">Connect external agent</DialogTitle>
                        <DialogDescription>
                            Register an agent that runs on its own machine. You will get its connection details next.
                        </DialogDescription>
                    </DialogHeader>
                    <Field label="Name" error={form.errors.name}>
                        <input
                            className={inputCls}
                            value={form.data.name}
                            onChange={(e) => {
                                const name = e.target.value;
                                form.setData((d) => ({ ...d, name, handle: d.handle === slug(d.name) ? slug(name) : d.handle }));
                            }}
                            autoFocus
                            required
                        />
                    </Field>
                    <Field label="Handle" hint="How people @mention it." error={form.errors.handle}>
                        <input className={inputCls} value={form.data.handle} onChange={(e) => form.setData('handle', slug(e.target.value))} required />
                    </Field>
                    <Field label="Role" error={form.errors.role}>
                        <input className={inputCls} placeholder="Research" value={form.data.role} onChange={(e) => form.setData('role', e.target.value)} />
                    </Field>
                    <Field label="Reports to" error={form.errors.manager_member_id}>
                        <select className={inputCls} value={form.data.manager_member_id} onChange={(e) => form.setData('manager_member_id', Number(e.target.value))}>
                            {managers.map((m) => (
                                <option key={m.member_id} value={m.member_id}>
                                    {m.name}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            Cancel
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            Create and connect
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
