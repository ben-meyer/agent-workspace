import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { formatCost } from '@/components/workspace/agent-status';
import { PageHeader } from '@/components/workspace/page-header';

type Log = {
    id: number;
    created_at: string | null;
    actor: { name: string; kind: string } | null;
    invoker: string | null;
    agent: string | null;
    action: string;
    subject: string | null;
    run_id: number | null;
    inputs: unknown;
    outputs: unknown;
    cost_micros: number;
};
type Paginated = {
    data: Log[];
    total: number;
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};
type Filters = { agent?: string; member?: string; action?: string; from?: string; to?: string };

export default function AuditIndex({
    logs,
    filters,
    agents,
    members,
    actions,
}: {
    logs: Paginated;
    filters: Filters;
    agents: { id: number; name: string }[];
    members: { id: number; name: string }[];
    actions: string[];
}) {
    const [f, setF] = useState<Filters>(filters ?? {});
    const apply = (next: Filters) => {
        const query = Object.fromEntries(Object.entries(next).filter(([, v]) => v));
        router.get('/audit', query, { preserveState: true, preserveScroll: true });
    };
    const field = 'min-h-9 rounded-lg border border-line-strong bg-white px-2 text-[13px] dark:bg-card';

    return (
        <>
            <Head title="Audit log" />
            <PageHeader title="Audit log" subtitle={`${logs.total} entries · append-only`} />
            <div className="flex w-full flex-col gap-4 px-4 py-6 sm:px-6">
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply(f);
                    }}
                    className="flex flex-wrap items-end gap-3"
                >
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                        Agent
                        <select className={field} value={f.agent ?? ''} onChange={(e) => setF({ ...f, agent: e.target.value })}>
                            <option value="">All agents</option>
                            {agents.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                        Human
                        <select className={field} value={f.member ?? ''} onChange={(e) => setF({ ...f, member: e.target.value })}>
                            <option value="">Everyone</option>
                            {members.map((a) => <option key={a.id} value={a.id}>{a.name}</option>)}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                        Action
                        <select className={field} value={f.action ?? ''} onChange={(e) => setF({ ...f, action: e.target.value })}>
                            <option value="">All actions</option>
                            {actions.map((a) => <option key={a} value={a}>{a}</option>)}
                        </select>
                    </label>
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                        From
                        <input type="date" className={field} value={f.from ?? ''} onChange={(e) => setF({ ...f, from: e.target.value })} />
                    </label>
                    <label className="flex flex-col gap-1 text-xs font-semibold">
                        To
                        <input type="date" className={field} value={f.to ?? ''} onChange={(e) => setF({ ...f, to: e.target.value })} />
                    </label>
                    <button type="submit" className="min-h-9 rounded-lg bg-brand px-4 text-[13px] font-semibold text-white hover:bg-brand-hover">Filter</button>
                    <button type="button" onClick={() => { setF({}); apply({}); }} className="min-h-9 rounded-lg px-3 text-[13px] text-ink-3 hover:bg-hover">Clear</button>
                </form>

                <div className="overflow-x-auto rounded-xl border border-line bg-white dark:bg-card">
                    <table className="w-full min-w-[820px] border-collapse text-left text-[13px]">
                        <thead>
                            <tr className="border-b border-line text-xs text-ink-3">
                                <th className="px-3 py-2.5 font-semibold">When</th>
                                <th className="px-3 py-2.5 font-semibold">Actor</th>
                                <th className="px-3 py-2.5 font-semibold">Invoker</th>
                                <th className="px-3 py-2.5 font-semibold">Action</th>
                                <th className="px-3 py-2.5 font-semibold">Subject</th>
                                <th className="px-3 py-2.5 font-semibold">Details</th>
                                <th className="px-3 py-2.5 text-right font-semibold">Cost</th>
                            </tr>
                        </thead>
                        <tbody>
                            {logs.data.length === 0 && (
                                <tr><td colSpan={7} className="px-3 py-8 text-center text-ink-3">No entries match.</td></tr>
                            )}
                            {logs.data.map((l) => (
                                <tr key={l.id} className="border-b border-line align-top last:border-0">
                                    <td className="px-3 py-2.5 whitespace-nowrap text-ink-3">{l.created_at ? new Date(l.created_at).toLocaleString() : ''}</td>
                                    <td className="px-3 py-2.5">
                                        {l.actor?.name ?? '—'}
                                        {l.actor?.kind === 'agent' && <span className="ml-1.5 rounded bg-[#EDEFF3] px-1 py-0.5 text-[10px] font-semibold dark:bg-hover">Agent</span>}
                                    </td>
                                    <td className="px-3 py-2.5">{l.invoker ?? '—'}</td>
                                    <td className="px-3 py-2.5 font-mono text-xs">{l.action}</td>
                                    <td className="px-3 py-2.5 text-ink-2">{l.subject ?? '—'}{l.run_id ? ` · run ${l.run_id}` : ''}</td>
                                    <td className="px-3 py-2.5">
                                        {l.inputs || l.outputs ? (
                                            <details>
                                                <summary className="cursor-pointer text-brand">Show</summary>
                                                {!!l.inputs && <pre className="mt-1.5 max-w-[360px] overflow-x-auto rounded bg-canvas p-2 text-[11px]">in: {JSON.stringify(l.inputs, null, 1)}</pre>}
                                                {!!l.outputs && <pre className="mt-1.5 max-w-[360px] overflow-x-auto rounded bg-canvas p-2 text-[11px]">out: {JSON.stringify(l.outputs, null, 1)}</pre>}
                                            </details>
                                        ) : '—'}
                                    </td>
                                    <td className="px-3 py-2.5 text-right tabular-nums">{l.cost_micros ? formatCost(l.cost_micros) : '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="flex items-center justify-between text-sm">
                    {logs.prev_page_url ? <Link href={logs.prev_page_url} className="text-brand">← Newer</Link> : <span />}
                    <span className="text-ink-3">Page {logs.current_page} of {logs.last_page}</span>
                    {logs.next_page_url ? <Link href={logs.next_page_url} className="text-brand">Older →</Link> : <span />}
                </div>
            </div>
        </>
    );
}
