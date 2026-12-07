import { Head, router, useForm } from '@inertiajs/react';
import { Plus, RefreshCw, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Field, Pill, Section, inputCls } from '@/components/agents/ui';
import { Button } from '@/components/ui/button';
import { timeAgo } from '@/components/workspace/agent-status';
import { PageHeader } from '@/components/workspace/page-header';

type Tool = {
    id: number;
    name: string;
    description: string | null;
    previous_description: string | null;
    review_status: 'new' | 'changed' | 'reviewed' | 'removed';
    kind: string;
};

type Server = {
    id: number;
    name: string;
    url: string;
    auth_type: 'none' | 'bearer' | 'header';
    auth_header: string | null;
    secret_set: boolean;
    last_synced_at: string | null;
    last_error: string | null;
    agents_count: number;
    tools: Tool[];
};

function AddServerForm({ onDone }: { onDone: () => void }) {
    const form = useForm({ name: '', url: '', auth_type: 'none', auth_header: '', secret: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post('/tools/servers', {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onDone();
            },
        });
    };

    return (
        <Section title="Add an MCP server" description="Remote servers only. The secret is stored encrypted and never shown again.">
            <form onSubmit={submit} className="grid gap-4 md:grid-cols-2">
                <Field label="Name" error={form.errors.name}>
                    <input className={inputCls} value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} placeholder="Accounting" required />
                </Field>
                <Field label="URL" error={form.errors.url}>
                    <input className={inputCls} type="url" value={form.data.url} onChange={(e) => form.setData('url', e.target.value)} placeholder="https://mcp.example.com/mcp" required />
                </Field>
                <Field label="Authentication" error={form.errors.auth_type}>
                    <select className={inputCls} value={form.data.auth_type} onChange={(e) => form.setData('auth_type', e.target.value)}>
                        <option value="none">None</option>
                        <option value="bearer">Bearer token</option>
                        <option value="header">Custom header</option>
                    </select>
                </Field>
                {form.data.auth_type === 'header' && (
                    <Field label="Header name" error={form.errors.auth_header}>
                        <input className={inputCls} value={form.data.auth_header} onChange={(e) => form.setData('auth_header', e.target.value)} placeholder="X-Api-Key" />
                    </Field>
                )}
                {form.data.auth_type !== 'none' && (
                    <Field label="Secret" error={form.errors.secret} hint="Never shown again after saving.">
                        <input className={inputCls} type="password" autoComplete="off" value={form.data.secret} onChange={(e) => form.setData('secret', e.target.value)} />
                    </Field>
                )}
                <div className="flex gap-2 md:col-span-2">
                    <Button type="submit" disabled={form.processing}>Add and sync</Button>
                    <Button type="button" variant="outline" onClick={onDone}>Cancel</Button>
                </div>
            </form>
        </Section>
    );
}

function ToolRow({ server, tool }: { server: Server; tool: Tool }) {
    const flagged = tool.review_status === 'new' || tool.review_status === 'changed';

    return (
        <li className={`flex flex-col gap-2 border-b border-line px-4 py-3 last:border-0 ${flagged ? 'bg-attention-soft/40' : ''}`}>
            <div className="flex flex-wrap items-center gap-2">
                <span className="font-mono text-[13px]">{tool.name}</span>
                <Pill>{tool.kind}</Pill>
                {tool.review_status === 'new' && <Pill tone="attention">New, review</Pill>}
                {tool.review_status === 'changed' && <Pill tone="attention">Changed, review</Pill>}
                {tool.review_status === 'reviewed' && <Pill tone="success">Reviewed</Pill>}
                {tool.review_status === 'removed' && <Pill tone="danger">Removed</Pill>}
                {flagged && (
                    <Button
                        size="sm"
                        variant="outline"
                        className="ml-auto"
                        onClick={() => router.post(`/tools/servers/${server.id}/tools/${tool.id}/review`, {}, { preserveScroll: true })}
                    >
                        Mark reviewed
                    </Button>
                )}
            </div>
            {tool.review_status === 'changed' && tool.previous_description !== null ? (
                <div className="grid gap-2 text-[13px] md:grid-cols-2">
                    <div className="rounded-lg bg-danger-soft p-3">
                        <div className="mb-1 text-[11px] font-semibold text-danger uppercase">Before</div>
                        <div className="whitespace-pre-wrap">{tool.previous_description}</div>
                    </div>
                    <div className="rounded-lg bg-success-soft p-3">
                        <div className="mb-1 text-[11px] font-semibold text-success uppercase">Now</div>
                        <div className="whitespace-pre-wrap">{tool.description}</div>
                    </div>
                </div>
            ) : (
                tool.description && <p className="m-0 text-[13px] text-ink-3">{tool.description}</p>
            )}
        </li>
    );
}

function ServerCard({ server }: { server: Server }) {
    const [syncing, setSyncing] = useState(false);
    const flagged = server.tools.filter((t) => t.review_status === 'new' || t.review_status === 'changed');
    const tools = server.tools.filter((t) => t.review_status !== 'removed');

    return (
        <Section
            id={`srv-${server.id}`}
            title={server.name}
            description={
                <>
                    <span className="font-mono">{server.url}</span> · {server.agents_count} agent{server.agents_count === 1 ? '' : 's'} attached
                </>
            }
            action={
                <div className="flex gap-2">
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={syncing}
                        onClick={() =>
                            router.post(`/tools/servers/${server.id}/sync`, {}, { preserveScroll: true, onStart: () => setSyncing(true), onFinish: () => setSyncing(false) })
                        }
                    >
                        <RefreshCw className={syncing ? 'animate-spin' : ''} /> Sync
                    </Button>
                    <Button
                        size="sm"
                        variant="outline"
                        aria-label={`Delete ${server.name}`}
                        onClick={() => {
                            if (confirm(`Remove ${server.name}? Agents lose access to its tools.`)) {
                                router.delete(`/tools/servers/${server.id}`, { preserveScroll: true });
                            }
                        }}
                    >
                        <Trash2 />
                    </Button>
                </div>
            }
        >
            <div className="flex flex-wrap items-center gap-3 text-[13px] text-ink-3">
                <span>
                    Auth: {server.auth_type === 'none' ? 'none' : server.auth_type === 'bearer' ? 'bearer token' : `header ${server.auth_header}`}
                    {server.secret_set && <span className="ml-1 font-mono text-ink-2">•••• set</span>}
                </span>
                <span>{server.last_synced_at ? `Synced ${timeAgo(server.last_synced_at)}` : 'Never synced'}</span>
            </div>
            {server.last_error && (
                <div className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-[13px] text-danger">{server.last_error}</div>
            )}
            {flagged.length > 0 && (
                <div className="flex items-center gap-3 rounded-lg border border-attention-line bg-attention-soft p-3 text-[13px] text-attention-ink">
                    <span className="flex-1">{flagged.length} tool{flagged.length === 1 ? '' : 's'} need review before any agent can use them.</span>
                    <Button size="sm" onClick={() => router.post(`/tools/servers/${server.id}/review`, {}, { preserveScroll: true })}>
                        Review all
                    </Button>
                </div>
            )}
            {tools.length === 0 ? (
                <p className="m-0 text-sm text-ink-3">No tools listed yet. Sync to fetch them.</p>
            ) : (
                <ul className="m-0 list-none overflow-hidden rounded-lg border border-line p-0">
                    {tools.map((t) => (
                        <ToolRow key={t.id} server={server} tool={t} />
                    ))}
                </ul>
            )}
        </Section>
    );
}

export default function ToolsIndex({ servers }: { servers: Server[] }) {
    const [adding, setAdding] = useState(servers.length === 0);

    return (
        <>
            <Head title="Tools" />
            <PageHeader
                title="Tools"
                subtitle="Remote MCP servers native agents can use"
                actions={
                    !adding && (
                        <Button size="sm" onClick={() => setAdding(true)}>
                            <Plus /> Add server
                        </Button>
                    )
                }
            />
            <div className="mx-auto flex w-full max-w-4xl flex-col gap-5 px-4 py-6 md:px-6">
                {adding && <AddServerForm onDone={() => setAdding(false)} />}
                {servers.map((s) => (
                    <ServerCard key={s.id} server={s} />
                ))}
                {servers.length === 0 && !adding && (
                    <div className="rounded-xl border border-dashed border-line-strong px-6 py-16 text-center text-ink-3">No servers yet.</div>
                )}
            </div>
        </>
    );
}
