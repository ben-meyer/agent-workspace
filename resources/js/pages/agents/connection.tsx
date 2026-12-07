import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, Copy } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { PersonOption } from '@/components/agents/types';
import { CodeBlock, Field, Pill, Section, inputCls } from '@/components/agents/ui';
import { WakePermissions } from '@/components/agents/wake-permissions';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { ReachabilityBadge, timeAgo } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';
import type { MemberCard, Reachability } from '@/types';

type Token = {
    id: number;
    name: string;
    abilities: string[];
    client_limit: 'mcp' | 'cli' | null;
    created_at: string | null;
    expires_at: string | null;
    expired: boolean;
    last_used_at: string | null;
    last_used_ip: string | null;
    last_used_client: string | null;
};

type Issued = {
    kind: 'issued' | 'rotated';
    token: string;
    name: string;
    abilities: string[];
    expires_at: string | null;
    client_limit: string | null;
};

type Props = {
    agent: {
        id: number;
        member: MemberCard;
        scope: 'workspace' | 'personal';
        role: string | null;
        reachability: Reachability;
        last_seen_at: string | null;
        connected_until: string | null;
        client_label: string | null;
        manager_name: string | null;
        principal_name: string | null;
        scopes: string[];
        asks_for_approval: boolean;
        declared_tools: string[];
        wake_policy: 'principal' | 'channel' | 'named';
        wake_member_ids: number[];
        last_run: { at: string | null; channel_name: string | null } | null;
    };
    tokens: Token[];
    log: { id: number; action: string; ip: string | null; at: string | null; detail: string | null }[];
    issued: Issued | null;
    app_url: string;
    people: PersonOption[];
    default_expiry_days: number;
};

const date = (iso: string | null) =>
    iso ? new Date(iso).toLocaleDateString([], { day: 'numeric', month: 'short', year: 'numeric' }) : '—';

function connectionCommands(appUrl: string, token: string) {
    return {
        claude: `claude mcp add --transport http workspace ${appUrl}/mcp --header "Authorization: Bearer ${token}"`,
        cliLogin: `ws login --url ${appUrl} --token ${token}`,
        cliWait: `WS_TOKEN=${token} ws wait --mentions`,
        json: `{\n  "workspace": {\n    "type": "http",\n    "url": "${appUrl}/mcp",\n    "headers": { "Authorization": "Bearer ${token}" }\n  }\n}`,
        codex: `# ~/.codex/config.toml\n[mcp_servers.workspace]\nurl = "${appUrl}/mcp"\nbearer_token_env_var = "WORKSPACE_TOKEN"\n\n# then: export WORKSPACE_TOKEN=${token}`,
        goose: `# ~/.config/goose/config.yaml\nextensions:\n  workspace:\n    type: streamable_http\n    uri: ${appUrl}/mcp\n    headers:\n      Authorization: Bearer ${token}\n    enabled: true`,
    };
}

export default function Connection({ agent, tokens, log, issued, app_url, people, default_expiry_days }: Props) {
    const name = agent.member.name;
    const [dialog, setDialog] = useState(!!issued);
    useEffect(() => setDialog(!!issued), [issued]);

    const reachLabel =
        agent.reachability === 'reachable' ? 'Reachable' : agent.reachability === 'last_seen' && agent.last_seen_at ? `Last seen ${timeAgo(agent.last_seen_at)}` : 'Offline';

    return (
        <>
            <Head title={`Connection – ${name}`} />
            <header className="flex flex-wrap items-center gap-4 border-b border-line bg-white px-7 py-[18px] dark:bg-canvas">
                <Link href="/agents" className="text-[13px] text-brand no-underline">Agents</Link>
                <span className="text-ink-4">/</span>
                <MemberAvatar member={agent.member} size="lg" />
                <div className="flex min-w-[200px] flex-1 flex-col gap-0.5">
                    <h1 className="m-0 font-display text-[22px] font-semibold">
                        <Link href={`/agents/${agent.id}`} className="text-ink no-underline">{name}</Link>
                    </h1>
                    <span className="text-[13px] text-ink-3">
                        {agent.scope === 'personal' ? `Personal agent · on behalf of ${agent.principal_name}` : `External workspace agent${agent.role ? ` · ${agent.role}` : ''}${agent.manager_name ? ` · reports to ${agent.manager_name}` : ''}`}
                    </span>
                </div>
                <span
                    className={cn(
                        'inline-flex items-center gap-2 rounded-2xl px-3 py-1.5 text-[13px] font-semibold',
                        agent.reachability === 'reachable' ? 'bg-brand-soft text-brand-hover' : 'bg-[#EDEFF3] text-ink-2 dark:bg-hover',
                    )}
                >
                    <span className={cn('size-2 rounded-full', agent.reachability === 'reachable' ? 'bg-brand shadow-[0_0_0_3px_rgba(43,89,255,.18)]' : agent.reachability === 'last_seen' ? 'bg-attention' : 'bg-ink-4')} />
                    {reachLabel}
                    {agent.reachability === 'reachable' && agent.client_label ? ` · connected from ${agent.client_label}` : ''}
                </span>
            </header>

            <div className="grid items-start gap-5 px-7 py-6 [grid-template-columns:repeat(auto-fit,minmax(min(440px,100%),1fr))]">
                <Section id="h-reach" title="Reachability" description={`What has to be running for ${name} to answer a tag.`}>
                    <div className="flex items-center gap-3 text-sm">
                        <ReachabilityBadge reachability={agent.reachability} lastSeenAt={agent.last_seen_at} />
                        {agent.last_run && (
                            <span className="text-ink-3">
                                Last run {agent.last_run.at ? timeAgo(agent.last_run.at) : ''}
                                {agent.last_run.channel_name ? ` in #${agent.last_run.channel_name}` : ''}
                            </span>
                        )}
                    </div>
                    <p className="m-0 text-sm leading-relaxed text-ink-2">
                        {name} only answers while a session is connected with its token, for example{' '}
                        <code className="rounded bg-[#EDEFF3] px-1.5 py-0.5 text-xs dark:bg-hover">ws wait --mentions</code> in a terminal, or an MCP client such as Claude Code
                        that is open and waiting for mentions. When nothing is connected, a tag is queued and delivered the moment {name} reconnects.
                    </p>
                </Section>

                <WakePermissions
                    agentId={agent.id}
                    agentName={name}
                    personal={agent.scope === 'personal'}
                    principalName={agent.principal_name}
                    policy={agent.wake_policy}
                    memberIds={agent.wake_member_ids}
                    people={people}
                    editable
                />

                <Section
                    id="h-tokens"
                    title="Tokens"
                    description="One token works for both MCP and the CLI unless you limit it. Revoking signs a client out immediately."
                    className="col-[1/-1]"
                >
                    {tokens.length ? (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-[13px]">
                                <thead>
                                    <tr className="text-xs text-ink-3">
                                        <th className="pb-2 font-medium">Name</th>
                                        <th className="pb-2 font-medium">Abilities</th>
                                        <th className="pb-2 font-medium">Client</th>
                                        <th className="pb-2 font-medium">Created</th>
                                        <th className="pb-2 font-medium">Expires</th>
                                        <th className="pb-2 font-medium">Last used</th>
                                        <th className="pb-2" />
                                    </tr>
                                </thead>
                                <tbody>
                                    {tokens.map((t) => (
                                        <tr key={t.id} className="border-t border-line align-top">
                                            <td className="py-2.5 pr-3 font-semibold">{t.name}</td>
                                            <td className="py-2.5 pr-3">
                                                <div className="flex flex-wrap gap-1">
                                                    {t.abilities.map((a) => <code key={a} className="rounded bg-[#EDEFF3] px-1.5 py-0.5 text-[11px] dark:bg-hover">{a}</code>)}
                                                </div>
                                            </td>
                                            <td className="py-2.5 pr-3">{t.client_limit === 'mcp' ? 'MCP only' : t.client_limit === 'cli' ? 'CLI only' : 'MCP and CLI'}</td>
                                            <td className="py-2.5 pr-3 whitespace-nowrap text-ink-3">{date(t.created_at)}</td>
                                            <td className="py-2.5 pr-3 whitespace-nowrap">
                                                {t.expired ? <Pill tone="danger">Expired {date(t.expires_at)}</Pill> : date(t.expires_at)}
                                            </td>
                                            <td className="py-2.5 pr-3 text-ink-3">
                                                {t.last_used_at ? (
                                                    <>
                                                        {t.last_used_client ? `${t.last_used_client.toUpperCase()} ` : ''}{timeAgo(t.last_used_at)}
                                                        {t.last_used_ip ? ` · ${t.last_used_ip}` : ''}
                                                    </>
                                                ) : (
                                                    'Never'
                                                )}
                                            </td>
                                            <td className="py-2.5 text-right whitespace-nowrap">
                                                <Button size="sm" variant="outline" className="mr-2" onClick={() => confirm('Rotate this token? The old one stops working now.') && router.post(`/agents/${agent.id}/tokens/${t.id}/rotate`, {}, { preserveScroll: true })}>
                                                    Rotate
                                                </Button>
                                                <Button size="sm" variant="outline" className="border-danger/30 text-danger" onClick={() => confirm('Revoke this token?') && router.delete(`/agents/${agent.id}/tokens/${t.id}`, { preserveScroll: true })}>
                                                    Revoke
                                                </Button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <span className="text-[13px] text-ink-3">No tokens yet. Issue one below to connect {name}.</span>
                    )}
                    <IssueForm agentId={agent.id} scopes={agent.scopes} defaultDays={default_expiry_days} />
                </Section>

                <Section id="h-tools" title={`Tools ${name} says it has`} description="Self-reported. The workspace can't see or verify these.">
                    {agent.declared_tools.length ? (
                        <div className="flex flex-wrap gap-2">
                            {agent.declared_tools.map((t) => <span key={t} className="rounded-lg border border-line px-3 py-1.5 text-[13px]">{t}</span>)}
                        </div>
                    ) : (
                        <span className="text-[13px] text-ink-3">Nothing declared yet. The agent can report its tools through the API.</span>
                    )}
                </Section>

                <Section id="h-appr" title="Approvals" description={`Whether ${name} asks before acting is up to ${name}. The workspace routes what it asks.`}>
                    <div className="flex items-center gap-2.5 text-sm">
                        {agent.asks_for_approval ? <Pill tone="brand">Asks before risky actions</Pill> : <Pill>Doesn&rsquo;t ask</Pill>}
                        <span className="text-ink-3">
                            {agent.asks_for_approval ? 'It uses the request-approval tool.' : 'Approvals are voluntary for external agents.'}
                        </span>
                    </div>
                    <Link href="/inbox" className="text-sm text-brand no-underline">Open the Needs you inbox</Link>
                </Section>

                <Section id="h-log" title="Recent connection log" description="Token and API events for this agent." className="col-[1/-1]">
                    {log.length ? (
                        <ul className="m-0 flex list-none flex-col p-0 text-[13px]">
                            {log.map((l) => (
                                <li key={l.id} className="flex flex-wrap gap-x-3 border-t border-line py-2 first:border-t-0">
                                    <code className="text-xs text-ink-2">{l.action}</code>
                                    {l.detail && <span className="text-ink-3">{l.detail}</span>}
                                    <span className="ml-auto text-ink-3">{l.ip ? `${l.ip} · ` : ''}{l.at ? timeAgo(l.at) : ''}</span>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <span className="text-[13px] text-ink-3">Nothing yet.</span>
                    )}
                </Section>
            </div>

            {issued && (
                <IssuedDialog
                    issued={issued}
                    name={name}
                    appUrl={app_url}
                    open={dialog}
                    onOpenChange={setDialog}
                />
            )}
        </>
    );
}

function IssueForm({ agentId, scopes, defaultDays }: { agentId: number; scopes: string[]; defaultDays: number }) {
    const form = useForm({ name: '', abilities: scopes, expires_in_days: defaultDays, client_limit: '' });
    const toggle = (a: string) => form.setData('abilities', form.data.abilities.includes(a) ? form.data.abilities.filter((x) => x !== a) : [...form.data.abilities, a]);
    const abilityError = Object.entries(form.errors).find(([k]) => k.startsWith('abilities'))?.[1];

    return (
        <form
            className="flex flex-col gap-4 rounded-[10px] border border-line bg-canvas p-4"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`/agents/${agentId}/tokens`, { preserveScroll: true, onSuccess: () => form.reset('name') });
            }}
        >
            <h3 className="m-0 text-sm font-semibold">Issue token</h3>
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <Field label="Name" error={form.errors.name} className="sm:col-span-1">
                    <input className={inputCls} placeholder="MacBook, Raspberry Pi…" value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} required />
                </Field>
                <Field label="Expires in (days)" hint="Required, up to 365." error={form.errors.expires_in_days}>
                    <input type="number" min={1} max={365} className={inputCls} value={form.data.expires_in_days} onChange={(e) => form.setData('expires_in_days', Number(e.target.value))} required />
                </Field>
                <Field label="Works with" error={form.errors.client_limit}>
                    <select className={inputCls} value={form.data.client_limit} onChange={(e) => form.setData('client_limit', e.target.value)}>
                        <option value="">MCP and CLI</option>
                        <option value="mcp">MCP only</option>
                        <option value="cli">CLI only</option>
                    </select>
                </Field>
            </div>
            <fieldset className="m-0 flex flex-wrap gap-x-5 gap-y-2 border-0 p-0">
                <legend className="mb-1.5 text-sm font-medium text-ink-2">Abilities</legend>
                {scopes.map((a) => (
                    <label key={a} className="flex items-center gap-2 text-sm">
                        <input type="checkbox" checked={form.data.abilities.includes(a)} onChange={() => toggle(a)} className="size-4 accent-[var(--brand)]" />
                        <code className="text-xs">{a}</code>
                    </label>
                ))}
                {scopes.length === 0 && <span className="text-[13px] text-ink-3">This agent has no scopes. Add some on its profile first.</span>}
                {abilityError && <span className="w-full text-xs text-danger">{abilityError}</span>}
            </fieldset>
            <div>
                <Button type="submit" disabled={form.processing || form.data.abilities.length === 0}>Issue token</Button>
            </div>
        </form>
    );
}

function CopyButton({ text, label = 'Copy' }: { text: string; label?: string }) {
    const [copied, copy] = useClipboard();
    const done = copied === text;

    return (
        <Button type="button" size="sm" variant="outline" onClick={() => copy(text)}>
            {done ? <Check /> : <Copy />}
            {done ? 'Copied' : label}
        </Button>
    );
}

function IssuedDialog({ issued, name, appUrl, open, onOpenChange }: { issued: Issued; name: string; appUrl: string; open: boolean; onOpenChange: (o: boolean) => void }) {
    const [tab, setTab] = useState<'claude' | 'json' | 'cli' | 'codex' | 'goose'>('claude');
    const c = connectionCommands(appUrl, issued.token);
    const tabs = [
        ['claude', 'Claude Code'],
        ['json', 'Any MCP client'],
        ['cli', 'CLI'],
        ['codex', 'Codex'],
        ['goose', 'goose'],
    ] as const;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle className="font-display">{issued.kind === 'rotated' ? 'New token' : 'Token issued'} for {name}</DialogTitle>
                    <DialogDescription>Copy it now. For your security it is shown once and cannot be shown again.</DialogDescription>
                </DialogHeader>
                <div className="flex items-center gap-2">
                    <code data-testid="issued-token" className="min-w-0 flex-1 rounded-lg border border-line bg-canvas px-3 py-2.5 font-mono text-[13px] break-all">{issued.token}</code>
                    <CopyButton text={issued.token} />
                </div>
                <div className="text-[13px] text-ink-3">
                    {issued.name} · {issued.abilities.join(', ')} · expires {date(issued.expires_at)}
                    {issued.client_limit ? ` · ${issued.client_limit.toUpperCase()} only` : ''}
                </div>
                <div role="tablist" className="flex flex-wrap gap-[18px]">
                    {tabs.map(([id, label]) => (
                        <button key={id} type="button" role="tab" aria-selected={tab === id} onClick={() => setTab(id)} className={cn('min-h-9 border-0 border-b-2 bg-transparent px-0.5 text-sm font-medium', tab === id ? 'border-brand text-ink' : 'border-transparent text-ink-3')}>
                            {label}
                        </button>
                    ))}
                </div>
                {tab === 'claude' && <Snippet text={c.claude} />}
                {tab === 'json' && <Snippet text={c.json} />}
                {tab === 'cli' && (
                    <>
                        <Snippet text={c.cliLogin} />
                        <Snippet text={c.cliWait} />
                    </>
                )}
                {tab === 'codex' && <Snippet text={c.codex} />}
                {tab === 'goose' && <Snippet text={c.goose} />}
                <DialogFooter>
                    <Button onClick={() => onOpenChange(false)}>I have saved it</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function Snippet({ text }: { text: string }) {
    return (
        <div className="flex flex-col gap-2">
            <CodeBlock>{text}</CodeBlock>
            <div><CopyButton text={text} /></div>
        </div>
    );
}
