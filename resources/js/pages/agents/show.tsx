import { Head, Link, router, useForm } from '@inertiajs/react';
import { Pencil, Plug } from 'lucide-react';
import type { ReactNode } from 'react';
import type { AgentProfile, ManagerOption, PersonOption } from '@/components/agents/types';
import { Field, Pill, Section, agentKind, inputCls } from '@/components/agents/ui';
import { WakePermissions } from '@/components/agents/wake-permissions';
import { Button } from '@/components/ui/button';
import { AgentStatusBadge, ReachabilityBadge, formatCost, formatDuration, timeAgo } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { Meter } from '@/components/workspace/meter';
import { cn } from '@/lib/utils';

type Props = {
    agent: AgentProfile;
    can: {
        manage: boolean;
        edit_wake: boolean;
        connection: boolean;
        resume: boolean;
        revoke: boolean;
        delete: boolean;
        edit_native: boolean;
    };
    manager_options: ManagerOption[];
    people: PersonOption[];
    channel_options: { id: number; name: string }[];
    abilities: string[];
};

const ABILITY_LABELS: Record<string, string> = {
    read: 'Read channels and threads',
    post: 'Post replies and progress',
    'kb:read': 'Read knowledge bases it is granted',
    'kb:write': 'Write to knowledge bases it is granted',
    approvals: 'Ask for approvals',
};

const runTone: Record<string, 'neutral' | 'brand' | 'attention' | 'danger' | 'success'> = {
    completed: 'success',
    running: 'brand',
    queued: 'neutral',
    waiting_approval: 'attention',
    failed: 'danger',
    breached: 'danger',
    stopped: 'neutral',
};

export default function AgentShow({ agent, can, manager_options, people, channel_options, abilities }: Props) {
    const personal = agent.scope === 'personal';

    return (
        <>
            <Head title={agent.member.name} />
            <header className="flex flex-wrap items-center gap-4 border-b border-line bg-white px-7 py-[18px] dark:bg-canvas">
                <Link href="/agents" className="text-[13px] text-brand no-underline">Agents</Link>
                <span className="text-ink-4">/</span>
                <MemberAvatar member={agent.member} size="lg" showStatus />
                <div className="flex min-w-[200px] flex-1 flex-col gap-0.5">
                    <h1 className="m-0 font-display text-[22px] font-semibold">{agent.member.name}</h1>
                    <span className="text-[13px] text-ink-3">
                        @{agent.member.handle}
                        {agent.role ? ` · ${agent.role}` : ''} · {agentKind({ type: agent.type, scope: agent.scope, principal_name: agent.principal?.name ?? null })}
                        {agent.manager && !personal && (
                            <>
                                {' '}· reports to{' '}
                                {agent.manager.agent_id ? (
                                    <Link href={`/agents/${agent.manager.agent_id}`} className="text-brand no-underline">{agent.manager.name}</Link>
                                ) : (
                                    agent.manager.name
                                )}
                            </>
                        )}
                    </span>
                    {personal && agent.principal && (
                        <span className="text-[13px] text-ink-3">
                            Acts on behalf of <b className="font-semibold text-ink-2">{agent.principal.name}</b>, only when asked. Access is capped at theirs.
                        </span>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <AgentStatusBadge status={agent.status} />
                    {agent.type === 'external' && <ReachabilityBadge reachability={agent.reachability} lastSeenAt={agent.last_seen_at} />}
                    {can.edit_native && (
                        <Button asChild variant="outline"><Link href={`/agents/${agent.id}/edit`}><Pencil /> Edit agent</Link></Button>
                    )}
                    {can.connection && (
                        <Button asChild variant="outline"><Link href={`/agents/${agent.id}/connection`}><Plug /> Connection</Link></Button>
                    )}
                </div>
            </header>

            <div className="grid items-start gap-5 px-7 py-6 [grid-template-columns:repeat(auto-fit,minmax(min(440px,100%),1fr))]">
                {agent.status === 'paused' && (
                    <div className="col-[1/-1] flex flex-wrap items-center gap-3 rounded-xl border border-attention-line bg-attention-soft px-4 py-3 text-sm text-attention-ink">
                        <span className="flex-1">
                            <b>Paused.</b> {agent.paused_reason ?? 'Stopped by a limit.'}
                        </span>
                        {can.resume && (
                            <Button onClick={() => router.post(`/agents/${agent.id}/resume`, {}, { preserveScroll: true })}>Resume</Button>
                        )}
                    </div>
                )}

                <Section id="h-about" title="About">
                    <p className="m-0 text-sm leading-relaxed text-ink-2">
                        {agent.description || <span className="text-ink-3">No description yet.</span>}
                    </p>
                    {agent.type === 'external' && (
                        <>
                            <div className="flex flex-wrap items-center gap-2.5 text-sm">
                                {agent.asks_for_approval ? (
                                    <Pill tone="brand">Asks before risky actions</Pill>
                                ) : (
                                    <Pill>Doesn&rsquo;t ask</Pill>
                                )}
                                <span className="text-ink-3">
                                    {agent.asks_for_approval
                                        ? 'It asks voluntarily through the approvals tool; the workspace routes what it asks.'
                                        : 'Approvals are voluntary for external agents, and this one does not ask.'}
                                </span>
                            </div>
                            {agent.client_label && (
                                <span className="text-[13px] text-ink-3">Runs on: {agent.client_label}</span>
                            )}
                        </>
                    )}
                    {agent.pending_approvals > 0 && (
                        <Link href="/inbox" className="w-fit text-sm font-semibold text-attention no-underline">
                            {agent.pending_approvals} approval{agent.pending_approvals === 1 ? '' : 's'} waiting on you
                        </Link>
                    )}
                </Section>

                {agent.type === 'external' && (
                    <Section
                        id="h-tools"
                        title={`Tools ${agent.member.name} says it has`}
                        description="Self-reported by the agent. The workspace can't see or verify these."
                    >
                        {agent.declared_tools.length ? (
                            <div className="flex flex-wrap gap-2">
                                {agent.declared_tools.map((t) => (
                                    <span key={t} className="rounded-lg border border-line px-3 py-1.5 text-[13px]">{t}</span>
                                ))}
                            </div>
                        ) : (
                            <span className="text-[13px] text-ink-3">It has not declared any tools yet.</span>
                        )}
                    </Section>
                )}

                <Section id="h-budget" title="Budget this month" description={`Period ${agent.budget.period}. Hard stop on breach, a warning at 80%.`}>
                    <Meter label="Runs" value={agent.budget.runs} max={agent.budget.run_limit} />
                    <Meter label="Posts" value={agent.budget.posts} max={agent.budget.post_limit} />
                    <Meter
                        label={agent.type === 'external' ? 'Cost (self-reported)' : 'Cost'}
                        value={agent.budget.cost_micros}
                        max={agent.budget.cost_limit_micros}
                        format={formatCost}
                    />
                </Section>

                <Section id="h-loop" title="Loop limits" description="Hard limits that stop runaway loops. Workspace-wide, set by the owner.">
                    <dl className="m-0 grid grid-cols-[1fr_auto] gap-x-4 gap-y-2 text-[13px]">
                        {agent.loop_limits.map((l) => (
                            <div key={l.label} className="col-span-2 grid grid-cols-subgrid">
                                <dt className="text-ink-2">
                                    {l.label} <span className="text-ink-4">· {l.hint}</span>
                                </dt>
                                <dd className="m-0 font-semibold tabular-nums">{l.value}</dd>
                            </div>
                        ))}
                    </dl>
                </Section>

                <Section id="h-channels" title="Channels" description="Where it can read and post.">
                    {agent.channels.length ? (
                        <div className="flex flex-wrap gap-2">
                            {agent.channels.map((c) => (
                                <Link key={c.id} href={`/channels/${c.id}`} className="rounded-lg border border-line px-3 py-1.5 text-[13px] text-ink-2 no-underline hover:bg-hover">
                                    <span className="text-ink-4">#</span>{c.name}
                                </Link>
                            ))}
                        </div>
                    ) : (
                        <span className="text-[13px] text-ink-3">Not in any channel yet.</span>
                    )}
                </Section>

                <Section id="h-kb" title="Knowledge bases" description="Granted per agent, never inherited. Managed in Knowledge.">
                    {agent.kb_grants.length ? (
                        <ul className="m-0 flex list-none flex-col gap-2 p-0">
                            {agent.kb_grants.map((g) => (
                                <li key={g.kb_id} className="flex justify-between text-[13px]">
                                    <Link href={`/knowledge/${g.kb_id}`} className="text-ink no-underline hover:text-brand">{g.name}</Link>
                                    <span className="text-ink-3">{g.access === 'write' ? 'Read + write' : 'Read'}</span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <span className="text-[13px] text-ink-3">No access to any knowledge base.</span>
                    )}
                </Section>

                {agent.type === 'external' && (
                    <Section id="h-skills" title="Skills" description="Attached skills it fetches through the API.">
                        {agent.skills.length ? (
                            <ul className="m-0 flex list-none flex-col gap-2 p-0">
                                {agent.skills.map((s) => (
                                    <li key={s.id} className="flex justify-between text-[13px]">
                                        <span>{s.name ?? s.slug}</span>
                                        <span className="text-ink-3">v{s.version}</span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <span className="text-[13px] text-ink-3">No skills attached.</span>
                        )}
                    </Section>
                )}

                {agent.reports.length > 0 && (
                    <Section id="h-reports" title="Reports" description="Agents that report to this one. It can mention and hand work to them.">
                        <ul className="m-0 flex list-none flex-col gap-2.5 p-0">
                            {agent.reports.map((r) => (
                                <li key={r.id}>
                                    <Link href={`/agents/${r.id}`} className="flex items-center gap-2.5 text-sm text-ink no-underline">
                                        <MemberAvatar member={r.member} size="sm" showStatus />
                                        <span className="font-semibold">{r.member.name}</span>
                                        <span className="text-xs text-ink-3">{r.role}</span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}

                <Section id="h-runs" title="Recent runs" className="col-[1/-1]">
                    {agent.runs.length ? (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-[13px]">
                                <thead>
                                    <tr className="text-xs text-ink-3">
                                        <th className="pb-2 font-medium">Status</th>
                                        <th className="pb-2 font-medium">Trigger</th>
                                        <th className="pb-2 font-medium">Duration</th>
                                        <th className="pb-2 font-medium">Steps</th>
                                        <th className="pb-2 font-medium">Cost</th>
                                        <th className="pb-2 font-medium">When</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {agent.runs.map((r) => (
                                        <tr key={r.id} className="border-t border-line align-top">
                                            <td className="py-2.5 pr-3"><Pill tone={runTone[r.status] ?? 'neutral'}>{r.status.replace('_', ' ')}</Pill></td>
                                            <td className="max-w-[420px] py-2.5 pr-3">
                                                {r.channel_id && r.thread_id ? (
                                                    <Link href={`/channels/${r.channel_id}/threads/${r.thread_id}`} className="text-ink no-underline hover:text-brand">
                                                        {r.excerpt || 'Open thread'}
                                                    </Link>
                                                ) : (
                                                    r.excerpt || '—'
                                                )}
                                                {r.channel_name && <span className="ml-1.5 text-ink-4">#{r.channel_name}</span>}
                                            </td>
                                            <td className="py-2.5 pr-3 tabular-nums">{formatDuration(r.duration_seconds)}</td>
                                            <td className="py-2.5 pr-3 tabular-nums">{r.steps_count}</td>
                                            <td className="py-2.5 pr-3 tabular-nums">{formatCost(r.cost_micros)}</td>
                                            <td className="py-2.5 whitespace-nowrap text-ink-3">{r.started_at ? timeAgo(r.started_at) : ''}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <span className="text-[13px] text-ink-3">No runs yet.</span>
                    )}
                </Section>

                {can.edit_wake && (
                    <WakePermissions
                        agentId={agent.id}
                        agentName={agent.member.name}
                        personal={personal}
                        principalName={agent.principal?.name}
                        policy={agent.wake_policy}
                        memberIds={agent.wake_member_ids}
                        people={people.filter((p) => p.member_id !== agent.principal?.member_id)}
                        editable
                    />
                )}

                {can.manage && (
                    <>
                        <GeneralForm agent={agent} managers={manager_options} />
                        <BudgetForm agent={agent} />
                        <ChannelsForm agent={agent} options={channel_options} />
                        <ScopesForm agent={agent} abilities={abilities} />
                    </>
                )}

                {(can.revoke || can.delete) && (
                    <Section id="h-danger" title="Remove access" description="Takes effect immediately." className="border-danger/30">
                        <div className="flex flex-wrap gap-2.5">
                            {can.revoke && (
                                <Button
                                    variant="outline"
                                    disabled={agent.token_count === 0}
                                    onClick={() => confirm(`Revoke all ${agent.token_count} token(s) for ${agent.member.name}?`) && router.post(`/agents/${agent.id}/revoke-tokens`, {}, { preserveScroll: true })}
                                >
                                    Revoke all tokens ({agent.token_count})
                                </Button>
                            )}
                            {can.delete && (
                                <Button
                                    variant="destructive"
                                    onClick={() => confirm(`Remove ${agent.member.name}? Its tokens are revoked and it leaves every channel.`) && router.delete(`/agents/${agent.id}`)}
                                >
                                    Remove agent
                                </Button>
                            )}
                        </div>
                    </Section>
                )}
            </div>
        </>
    );
}

function SaveRow({ processing, dirty, note }: { processing: boolean; dirty: boolean; note?: ReactNode }) {
    return (
        <div className="flex items-center gap-3">
            <Button type="submit" disabled={processing || !dirty}>Save</Button>
            {note && <span className="text-xs text-ink-3">{note}</span>}
        </div>
    );
}

function GeneralForm({ agent, managers }: { agent: AgentProfile; managers: ManagerOption[] }) {
    const personal = agent.scope === 'personal';
    const form = useForm({
        role: agent.role ?? '',
        description: agent.description ?? '',
        manager_member_id: agent.manager?.member_id ?? '',
    });
    const payload = personal ? { role: form.data.role, description: form.data.description } : form.data;

    return (
        <Section id="h-general" title="Role and manager" description="Every agent has exactly one manager: Ben or another agent.">
            <form
                className="flex flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.transform(() => payload);
                    form.patch(`/agents/${agent.id}`, { preserveScroll: true });
                }}
            >
                <Field label="Role" error={form.errors.role}>
                    <input className={inputCls} value={form.data.role} onChange={(e) => form.setData('role', e.target.value)} />
                </Field>
                <Field label="Description" error={form.errors.description}>
                    <textarea className={cn(inputCls, 'h-24 py-2')} value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} />
                </Field>
                {!personal && (
                    <Field
                        label="Reports to"
                        error={form.errors.manager_member_id}
                        hint="A manager can't grant its reports anything it doesn't hold itself (channels, skills, budget)."
                    >
                        <select className={inputCls} value={form.data.manager_member_id} onChange={(e) => form.setData('manager_member_id', Number(e.target.value))}>
                            {managers.map((m) => (
                                <option key={m.member_id} value={m.member_id}>{m.name}</option>
                            ))}
                        </select>
                    </Field>
                )}
                <SaveRow processing={form.processing} dirty={form.isDirty} />
            </form>
        </Section>
    );
}

function BudgetForm({ agent }: { agent: AgentProfile }) {
    const form = useForm({
        monthly_run_limit: agent.limits.monthly_run_limit,
        monthly_post_limit: agent.limits.monthly_post_limit,
        monthly_cost_usd: agent.limits.monthly_cost_usd,
        per_run_action_limit: agent.limits.per_run_action_limit,
    });
    const num = (k: keyof typeof form.data) => (e: React.ChangeEvent<HTMLInputElement>) => form.setData(k, Number(e.target.value));

    return (
        <Section id="h-limits" title="Budgets and limits" description="0 means nothing allowed. Hard stop on breach.">
            <form
                className="grid grid-cols-2 gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.patch(`/agents/${agent.id}`, { preserveScroll: true });
                }}
            >
                <Field label="Runs per month" error={form.errors.monthly_run_limit}>
                    <input type="number" min={0} className={inputCls} value={form.data.monthly_run_limit} onChange={num('monthly_run_limit')} />
                </Field>
                <Field label="Posts per month" error={form.errors.monthly_post_limit}>
                    <input type="number" min={0} className={inputCls} value={form.data.monthly_post_limit} onChange={num('monthly_post_limit')} />
                </Field>
                <Field label="Cost per month (USD)" hint="0 = no cost cap" error={form.errors.monthly_cost_usd}>
                    <input type="number" min={0} step="0.01" className={inputCls} value={form.data.monthly_cost_usd} onChange={num('monthly_cost_usd')} />
                </Field>
                <Field label="Actions per run" error={form.errors.per_run_action_limit}>
                    <input type="number" min={1} className={inputCls} value={form.data.per_run_action_limit} onChange={num('per_run_action_limit')} />
                </Field>
                <div className="col-span-2"><SaveRow processing={form.processing} dirty={form.isDirty} /></div>
            </form>
        </Section>
    );
}

function ChannelsForm({ agent, options }: { agent: AgentProfile; options: { id: number; name: string }[] }) {
    const form = useForm({ channel_ids: agent.channels.map((c) => c.id) });
    const toggle = (id: number) =>
        form.setData('channel_ids', form.data.channel_ids.includes(id) ? form.data.channel_ids.filter((c) => c !== id) : [...form.data.channel_ids, id]);

    return (
        <Section id="h-membership" title="Channel membership" description="Least privilege: it can only see channels it is added to.">
            <form
                className="flex flex-col gap-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.patch(`/agents/${agent.id}`, { preserveScroll: true });
                }}
            >
                <div className="flex flex-wrap gap-2">
                    {options.map((c) => {
                        const on = form.data.channel_ids.includes(c.id);

                        return (
                            <label key={c.id} className={cn('flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-[13px]', on ? 'border-brand bg-brand-soft text-brand-hover' : 'border-line')}>
                                <input type="checkbox" className="sr-only" checked={on} onChange={() => toggle(c.id)} />
                                <span className="text-ink-4">#</span>{c.name}
                            </label>
                        );
                    })}
                    {options.length === 0 && <span className="text-[13px] text-ink-3">No channels yet.</span>}
                </div>
                {form.errors.channel_ids && <span className="text-xs text-danger">{form.errors.channel_ids}</span>}
                <SaveRow processing={form.processing} dirty={form.isDirty} />
            </form>
        </Section>
    );
}

function ScopesForm({ agent, abilities }: { agent: AgentProfile; abilities: string[] }) {
    const form = useForm({ scopes: agent.scopes });
    const toggle = (a: string) =>
        form.setData('scopes', form.data.scopes.includes(a) ? form.data.scopes.filter((s) => s !== a) : [...form.data.scopes, a]);

    return (
        <Section id="h-scopes" title="Scopes" description="What its tokens can ever do. Existing tokens keep their own abilities until rotated.">
            <form
                className="flex flex-col gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.patch(`/agents/${agent.id}`, { preserveScroll: true });
                }}
            >
                {abilities.map((a) => (
                    <label key={a} className="flex items-center gap-2.5 text-sm">
                        <input type="checkbox" checked={form.data.scopes.includes(a)} onChange={() => toggle(a)} className="size-4 accent-[var(--brand)]" />
                        <code className="rounded bg-[#EDEFF3] px-1.5 py-0.5 text-xs dark:bg-hover">{a}</code>
                        <span className="text-ink-3">{ABILITY_LABELS[a]}</span>
                    </label>
                ))}
                {form.errors.scopes && <span className="text-xs text-danger">{form.errors.scopes}</span>}
                <SaveRow processing={form.processing} dirty={form.isDirty} note="A manager agent can't give a report more than it holds itself." />
            </form>
        </Section>
    );
}
