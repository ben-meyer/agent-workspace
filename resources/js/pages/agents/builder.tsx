import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Field, Pill, Section, inputCls } from '@/components/agents/ui';
import { ToolTable } from '@/components/builder/tool-table';
import { AVATAR_COLORS, slugify } from '@/components/builder/types';
import type { BuilderProps, Policy } from '@/components/builder/types';
import { Button } from '@/components/ui/button';
import { AgentStatusBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { PageHeader } from '@/components/workspace/page-header';
import type { AgentStatus } from '@/types';

type KbGrant = { kb_id: number; access: 'read' | 'write' };

const toggle = (list: number[], id: number) =>
    list.includes(id) ? list.filter((x) => x !== id) : [...list, id];

const initials = (name: string) =>
    name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((w) => w[0]?.toUpperCase())
        .join('') || '?';

export default function AgentBuilder({ agent, options, can, owner_member_id }: BuilderProps) {
    const editing = agent !== null;
    const defaultProvider = options.providers.find((p) => p.id === (agent?.provider ?? 'greenpt')) ?? options.providers[0];
    const [handleTouched, setHandleTouched] = useState(editing);

    const form = useForm({
        name: agent?.name ?? '',
        handle: agent?.handle ?? '',
        avatar_color: agent?.avatar_color ?? AVATAR_COLORS[0],
        role: agent?.role ?? '',
        instructions: agent?.instructions ?? '',
        provider: defaultProvider?.id ?? 'greenpt',
        model: agent?.model ?? (agent ? '' : (defaultProvider?.default_model ?? '')),
        manager_member_id: String(agent?.manager_member_id ?? owner_member_id ?? ''),
        channel_ids: agent?.channel_ids ?? ([] as number[]),
        wake_policy: agent?.wake_policy ?? 'named',
        wake_member_ids: agent?.wake_member_ids ?? ([] as number[]),
        kb_grants: (agent?.kb_grants ?? []) as KbGrant[],
        monthly_run_limit: String(agent?.monthly_run_limit ?? options.suggested_budget.monthly_run_limit),
        monthly_post_limit: String(agent?.monthly_post_limit ?? options.suggested_budget.monthly_post_limit),
        monthly_cost_usd: String(agent?.monthly_cost_usd ?? options.suggested_budget.monthly_cost_usd),
        per_run_action_limit: String(agent?.per_run_action_limit ?? options.suggested_budget.per_run_action_limit),
        mcp_server_ids: agent?.mcp_server_ids ?? ([] as number[]),
        tool_policies: (agent?.tool_policies ?? {}) as Record<string, Policy>,
    });
    const { data, setData, errors } = form;
    const err = errors as Record<string, string | undefined>;

    const provider = options.providers.find((p) => p.id === data.provider);
    const leavesEu = provider ? !provider.eu : false;
    const attached = options.mcp_servers.filter((s) => data.mcp_server_ids.includes(s.id));

    const setName = (name: string) => {
        setData((d) => ({ ...d, name, handle: handleTouched ? d.handle : slugify(name) }));
    };

    const setProvider = (id: string) => {
        const p = options.providers.find((x) => x.id === id);
        setData((d) => ({ ...d, provider: id, model: p?.default_model ?? '' }));
    };

    const grantFor = (kbId: number) => data.kb_grants.find((g) => g.kb_id === kbId);
    const setGrant = (kbId: number, access: 'none' | 'read' | 'write') =>
        setData(
            'kb_grants',
            access === 'none'
                ? data.kb_grants.filter((g) => g.kb_id !== kbId)
                : [...data.kb_grants.filter((g) => g.kb_id !== kbId), { kb_id: kbId, access }],
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => {
            const out: Record<string, unknown> = {
                ...d,
                manager_member_id: d.manager_member_id || null,
                // Only policies for attached servers' tools are meaningful.
                tool_policies: d.tool_policies,
            };
            if (editing) delete out.handle;
            if (!can.grant_kbs) delete out.kb_grants;

            return out as typeof d;
        });
        if (editing) {
            form.put(`/agents/${agent.id}/native`, { preserveScroll: true });
        } else {
            form.post('/agents');
        }
    };

    const preview = {
        id: agent?.id ?? 0,
        kind: 'agent' as const,
        handle: data.handle,
        name: data.name || 'New agent',
        initials: initials(data.name),
        avatar_color: data.avatar_color,
        avatar_url: null,
        agent: null,
    };

    return (
        <>
            <Head title={editing ? `Edit ${agent.name}` : 'New native agent'} />
            <form onSubmit={submit}>
                <PageHeader
                    title={editing ? agent.name : 'New native agent'}
                    subtitle={
                        <>
                            <Link href="/agents" className="mr-2 text-[13px]">Agents</Link>
                            Native agent · runs in the workspace
                        </>
                    }
                    actions={
                        <>
                            {editing && <AgentStatusBadge status={agent.status as AgentStatus} />}
                            <Button type="submit" disabled={form.processing}>
                                {editing ? 'Save' : 'Create agent'}
                            </Button>
                        </>
                    }
                />
                <div className="grid items-start gap-5 p-4 md:p-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                    <div className="grid items-start gap-5 xl:grid-cols-2">
                        <Section id="h-id" title="Identity" className="xl:col-span-2">
                            <div className="grid gap-4 md:grid-cols-2">
                                <Field label="Name" error={errors.name}>
                                    <input className={inputCls} value={data.name} onChange={(e) => setName(e.target.value)} required maxLength={80} />
                                </Field>
                                <Field
                                    label="Handle"
                                    error={errors.handle}
                                    hint={editing ? 'The handle cannot be changed.' : 'Used for @mentions. Derived from the name.'}
                                >
                                    <input
                                        className={inputCls}
                                        value={data.handle}
                                        disabled={editing}
                                        onChange={(e) => {
                                            setHandleTouched(true);
                                            setData('handle', e.target.value.toLowerCase());
                                        }}
                                    />
                                </Field>
                            </div>
                            <div className="flex flex-col gap-1.5 text-sm">
                                <span className="font-medium text-ink-2">Avatar colour</span>
                                <div className="flex flex-wrap gap-2" role="radiogroup" aria-label="Avatar colour">
                                    {AVATAR_COLORS.map((c) => (
                                        <button
                                            key={c}
                                            type="button"
                                            role="radio"
                                            aria-checked={data.avatar_color === c}
                                            aria-label={c}
                                            onClick={() => setData('avatar_color', c)}
                                            className="size-8 rounded-lg ring-offset-2 ring-offset-white dark:ring-offset-canvas"
                                            style={{ backgroundColor: c, boxShadow: data.avatar_color === c ? `0 0 0 2px ${c}` : undefined }}
                                        />
                                    ))}
                                </div>
                                {errors.avatar_color && <span className="text-xs text-danger">{errors.avatar_color}</span>}
                            </div>
                        </Section>

                        <Section id="h-role" title="Role and instructions" className="xl:col-span-2">
                            <Field label="Role" error={errors.role}>
                                <input className={inputCls} value={data.role} onChange={(e) => setData('role', e.target.value)} placeholder="Finance: invoices, spend and month-end" />
                            </Field>
                            <Field
                                label="Instructions"
                                error={errors.instructions}
                                hint="Shared playbooks live in a KB the agent is granted. Native agents don't use skills."
                            >
                                <textarea
                                    rows={7}
                                    className="w-full resize-y rounded-lg border border-line-strong bg-white px-3 py-2.5 text-sm leading-relaxed outline-none focus-visible:border-brand focus-visible:ring-[3px] focus-visible:ring-brand/20 dark:bg-card"
                                    value={data.instructions}
                                    onChange={(e) => setData('instructions', e.target.value)}
                                />
                            </Field>
                            <div className="grid gap-4 md:grid-cols-2">
                                <Field label="Provider" error={errors.provider}>
                                    <select className={inputCls} value={data.provider} onChange={(e) => setProvider(e.target.value)}>
                                        {options.providers.map((p) => (
                                            <option key={p.id} value={p.id}>{p.label}</option>
                                        ))}
                                    </select>
                                </Field>
                                <Field label="Model" error={errors.model} hint="Leave empty for the provider default.">
                                    <input className={inputCls} value={data.model} onChange={(e) => setData('model', e.target.value)} />
                                </Field>
                            </div>
                            {leavesEu && (
                                <div className="rounded-lg border border-attention-line bg-attention-soft p-3 text-[13px] text-attention-ink" role="note">
                                    Data leaves the EU. Prompts and the knowledge this agent reads are sent to {provider?.label}. This is recorded in the audit log.
                                </div>
                            )}
                            <Field label="Reports to" error={errors.manager_member_id}>
                                <select className={inputCls} value={data.manager_member_id} onChange={(e) => setData('manager_member_id', e.target.value)}>
                                    {options.managers.map((m) => (
                                        <option key={m.member_id} value={m.member_id}>
                                            {m.name} ({m.kind === 'agent' ? 'agent' : 'owner'})
                                        </option>
                                    ))}
                                </select>
                            </Field>
                        </Section>

                        <Section id="h-wake" title="Channels and wake" description="Nobody can wake the agent until you allow it.">
                            <fieldset className="flex flex-col gap-2 border-0 p-0">
                                <legend className="mb-1 text-sm font-medium text-ink-2">Channels</legend>
                                {options.channels.length === 0 && <span className="text-[13px] text-ink-3">No channels yet.</span>}
                                {options.channels.map((c) => (
                                    <label key={c.id} className="flex min-h-8 items-center gap-2 text-sm">
                                        <input type="checkbox" checked={data.channel_ids.includes(c.id)} onChange={() => setData('channel_ids', toggle(data.channel_ids, c.id))} />
                                        <span className="text-ink-4">#</span>{c.name}
                                    </label>
                                ))}
                            </fieldset>
                            <Field label="Who can wake it" error={errors.wake_policy}>
                                <select className={inputCls} value={data.wake_policy} onChange={(e) => setData('wake_policy', e.target.value as 'channel' | 'named')}>
                                    <option value="named">Named people only</option>
                                    <option value="channel">Anyone in its channels</option>
                                </select>
                            </Field>
                            {data.wake_policy === 'named' && (
                                <fieldset className="flex max-h-48 flex-col gap-1 overflow-y-auto border-0 p-0">
                                    <legend className="mb-1 text-sm font-medium text-ink-2">Named people</legend>
                                    {options.members.map((m) => (
                                        <label key={m.id} className="flex min-h-8 items-center gap-2 text-sm">
                                            <input type="checkbox" checked={data.wake_member_ids.includes(m.id)} onChange={() => setData('wake_member_ids', toggle(data.wake_member_ids, m.id))} />
                                            {m.name}
                                            {m.kind === 'agent' && <Pill>agent</Pill>}
                                        </label>
                                    ))}
                                </fieldset>
                            )}
                        </Section>

                        <Section id="h-kb" title="Knowledge bases" description={can.grant_kbs ? 'Grant access per knowledge base.' : 'Only the owner can grant knowledge base access.'}>
                            {options.kbs.length === 0 && <span className="text-[13px] text-ink-3">No knowledge bases yet.</span>}
                            <ul className="m-0 flex list-none flex-col gap-2 p-0">
                                {options.kbs.map((kb) => (
                                    <li key={kb.id} className="flex items-center justify-between gap-3 text-sm">
                                        <span>{kb.name}</span>
                                        <select
                                            aria-label={`Access to ${kb.name}`}
                                            disabled={!can.grant_kbs}
                                            className="h-9 rounded-lg border border-line-strong bg-white px-2 text-sm dark:bg-card"
                                            value={grantFor(kb.id)?.access ?? 'none'}
                                            onChange={(e) => setGrant(kb.id, e.target.value as 'none' | 'read' | 'write')}
                                        >
                                            <option value="none">No access</option>
                                            <option value="read">Read</option>
                                            <option value="write">Read + write</option>
                                        </select>
                                    </li>
                                ))}
                            </ul>
                            {err.kb_grants && <span className="text-xs text-danger">{err.kb_grants}</span>}
                        </Section>

                        <Section id="h-budget" title="Budgets" description="Monthly limits. The agent pauses when it hits one.">
                            <div className="grid grid-cols-2 gap-3">
                                <Field label="Runs a month" error={errors.monthly_run_limit}>
                                    <input className={inputCls} type="number" min={0} value={data.monthly_run_limit} onChange={(e) => setData('monthly_run_limit', e.target.value)} />
                                </Field>
                                <Field label="Posts a month" error={errors.monthly_post_limit}>
                                    <input className={inputCls} type="number" min={0} value={data.monthly_post_limit} onChange={(e) => setData('monthly_post_limit', e.target.value)} />
                                </Field>
                                <Field label="Cost a month (USD)" error={errors.monthly_cost_usd}>
                                    <input className={inputCls} type="number" min={0} step="0.01" value={data.monthly_cost_usd} onChange={(e) => setData('monthly_cost_usd', e.target.value)} />
                                </Field>
                                <Field label="Actions per run" error={errors.per_run_action_limit}>
                                    <input className={inputCls} type="number" min={1} value={data.per_run_action_limit} onChange={(e) => setData('per_run_action_limit', e.target.value)} />
                                </Field>
                            </div>
                        </Section>

                        <Section
                            id="h-mcp"
                            title="MCP servers and tools"
                            description="Remote servers only. The agent can't see their credentials."
                            className="xl:col-span-2"
                            action={can.manage_servers && <Link href="/tools" className="text-[13px]">Manage servers</Link>}
                        >
                            {options.mcp_servers.length === 0 ? (
                                <span className="text-[13px] text-ink-3">No MCP servers registered yet.</span>
                            ) : (
                                <div className="flex flex-wrap gap-3">
                                    {options.mcp_servers.map((s) => (
                                        <label key={s.id} className="flex min-h-9 items-center gap-2 rounded-lg border border-line-strong px-3 text-sm">
                                            <input type="checkbox" checked={data.mcp_server_ids.includes(s.id)} onChange={() => setData('mcp_server_ids', toggle(data.mcp_server_ids, s.id))} />
                                            {s.name}
                                        </label>
                                    ))}
                                </div>
                            )}
                            {attached.map((s) => (
                                <div key={s.id} className="flex flex-col gap-2">
                                    <div className="text-sm font-semibold">
                                        {s.name} <span className="font-normal text-ink-3">· {s.tools.length} tools</span>
                                    </div>
                                    <ToolTable
                                        server={s}
                                        policies={data.tool_policies}
                                        onChange={(id, p) => setData('tool_policies', { ...data.tool_policies, [id]: p })}
                                    />
                                </div>
                            ))}
                            <span className="text-[13px] text-ink-3">
                                Ask stops the run and sends the call to the invoker's "Needs you" inbox. New or changed tools stay on Deny until reviewed.
                            </span>
                            {err.tool_policies && <span className="text-xs text-danger">{err.tool_policies}</span>}
                        </Section>
                    </div>

                    <aside className="lg:sticky lg:top-4" aria-label="Preview">
                        <div className="flex flex-col gap-4 rounded-xl border border-line bg-white p-5 dark:bg-card">
                            <span className="text-xs font-semibold tracking-[.05em] text-ink-3 uppercase">Preview</span>
                            <div className="flex items-center gap-3">
                                <MemberAvatar member={preview} size="lg" />
                                <div className="flex min-w-0 flex-col">
                                    <span className="truncate font-display text-lg font-semibold">{preview.name}</span>
                                    <span className="truncate text-[13px] text-ink-3">@{data.handle || 'handle'}</span>
                                </div>
                            </div>
                            <p className="m-0 text-sm text-ink-2">{data.role || 'No role yet'}</p>
                            <div className="flex flex-wrap gap-1.5">
                                <Pill tone="brand">Native agent</Pill>
                                <Pill tone={leavesEu ? 'attention' : 'success'}>{leavesEu ? 'Data leaves the EU' : 'EU'}</Pill>
                                <Pill>{data.wake_policy === 'named' ? `${data.wake_member_ids.length} can wake` : 'Anyone in channels'}</Pill>
                            </div>
                            <dl className="m-0 grid grid-cols-[1fr_auto] gap-x-3 gap-y-1.5 text-[13px]">
                                <dt className="text-ink-3">Runs a month</dt><dd className="m-0 font-medium">{data.monthly_run_limit || 0}</dd>
                                <dt className="text-ink-3">Posts a month</dt><dd className="m-0 font-medium">{data.monthly_post_limit || 0}</dd>
                                <dt className="text-ink-3">Cost a month</dt><dd className="m-0 font-medium">${Number(data.monthly_cost_usd || 0).toFixed(2)}</dd>
                                <dt className="text-ink-3">Channels</dt><dd className="m-0 font-medium">{data.channel_ids.length}</dd>
                                <dt className="text-ink-3">Servers</dt><dd className="m-0 font-medium">{data.mcp_server_ids.length}</dd>
                            </dl>
                        </div>
                    </aside>
                </div>
            </form>
        </>
    );
}
