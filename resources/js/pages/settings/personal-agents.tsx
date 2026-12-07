import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { PersonOption } from '@/components/agents/types';
import { Field, Pill, inputCls } from '@/components/agents/ui';
import { Button } from '@/components/ui/button';
import Heading from '@/components/heading';
import { AgentStatusBadge, ReachabilityBadge } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import type { AgentStatus, MemberCard, Reachability } from '@/types';

type PersonalAgent = {
    id: number;
    member: MemberCard;
    status: AgentStatus;
    reachability: Reachability;
    last_seen_at: string | null;
    scopes: string[];
    post_mode: 'direct' | 'draft';
    wake_policy: 'principal' | 'named';
    tokens: number;
    channels: string[];
};

type Props = {
    agents: PersonalAgent[];
    channels: { id: number; name: string; visibility: string }[];
    people: PersonOption[];
};

const slug = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 32);

export default function PersonalAgents({ agents, channels, people }: Props) {
    const [limit, setLimit] = useState(false);
    const form = useForm({
        name: '',
        handle: '',
        scopes: ['read', 'post'] as string[],
        channel_ids: [] as number[],
        post_mode: 'direct',
        wake_policy: 'principal',
        wake_member_ids: [] as number[],
    });

    const toggle = <K extends 'scopes' | 'channel_ids' | 'wake_member_ids'>(key: K, value: K extends 'scopes' ? string : number) => {
        const list = form.data[key] as (string | number)[];
        form.setData(key, (list.includes(value) ? list.filter((x) => x !== value) : [...list, value]) as never);
    };

    return (
        <>
            <Head title="Personal agents" />
            <div className="space-y-6">
                <Heading
                    variant="small"
                    title="Personal agents"
                    description="Connect an agent you run yourself, such as Claude Code on your laptop. It posts as itself, on your behalf, only when you ask it to."
                />

                {agents.length > 0 && (
                    <ul className="m-0 flex list-none flex-col gap-3 p-0">
                        {agents.map((a) => (
                            <li key={a.id} className="flex flex-col gap-3 rounded-xl border border-line bg-white p-4 dark:bg-card">
                                <div className="flex items-center gap-3">
                                    <MemberAvatar member={a.member} showStatus />
                                    <div className="flex min-w-0 flex-1 flex-col">
                                        <Link href={`/agents/${a.id}`} className="truncate text-sm font-semibold text-ink no-underline">{a.member.name}</Link>
                                        <span className="text-xs text-ink-3">@{a.member.handle}</span>
                                    </div>
                                    <AgentStatusBadge status={a.status} />
                                </div>
                                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-ink-3">
                                    <ReachabilityBadge reachability={a.reachability} lastSeenAt={a.last_seen_at} />
                                    <span>{a.scopes.includes('post') ? (a.post_mode === 'draft' ? 'Drafts for you' : 'Posts directly') : 'Read only'}</span>
                                    <span>{a.wake_policy === 'principal' ? 'Only you can wake it' : 'Named people can wake it'}</span>
                                    <span>{a.channels.length ? a.channels.map((c) => `#${c}`).join(', ') : 'No channels'}</span>
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button asChild size="sm" variant="outline"><Link href={`/agents/${a.id}/connection`}>Connection and tokens</Link></Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={a.tokens === 0}
                                        onClick={() => confirm(`Revoke all ${a.tokens} token(s) for ${a.member.name}?`) && router.post(`/agents/${a.id}/revoke-tokens`, {}, { preserveScroll: true })}
                                    >
                                        Revoke all tokens ({a.tokens})
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        className="border-danger/30 text-danger"
                                        onClick={() => confirm(`Delete ${a.member.name}? Its tokens are revoked and it leaves every channel.`) && router.delete(`/agents/${a.id}`)}
                                    >
                                        Delete
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}

                <form
                    className="flex flex-col gap-5 rounded-xl border border-line bg-white p-5 dark:bg-card"
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.transform((d) => ({
                            ...d,
                            channel_ids: limit ? d.channel_ids : [],
                            wake_member_ids: d.wake_policy === 'named' ? d.wake_member_ids : [],
                        }));
                        form.post('/settings/personal-agents');
                    }}
                >
                    <h3 className="m-0 font-display text-base font-semibold">Connect a personal agent</h3>
                    <Field label="Name" error={form.errors.name}>
                        <input
                            className={inputCls}
                            placeholder="Claude Code on MacBook"
                            value={form.data.name}
                            onChange={(e) => {
                                const name = e.target.value;
                                form.setData((d) => ({ ...d, name, handle: d.handle === slug(d.name) ? slug(name) : d.handle }));
                            }}
                            required
                        />
                    </Field>
                    <Field label="Handle" hint="How people @mention it." error={form.errors.handle}>
                        <input className={inputCls} value={form.data.handle} onChange={(e) => form.setData('handle', slug(e.target.value))} required />
                    </Field>

                    <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
                        <legend className="mb-1 text-sm font-medium text-ink-2">What it can do</legend>
                        <label className="flex items-center gap-2.5 text-sm">
                            <input type="checkbox" checked disabled className="size-4" /> Read channels and threads
                        </label>
                        <label className="flex items-center gap-2.5 text-sm">
                            <input type="checkbox" checked={form.data.scopes.includes('post')} onChange={() => toggle('scopes', 'post')} className="size-4 accent-[var(--brand)]" /> Post replies
                        </label>
                        <span className="text-xs text-ink-3">Its access is capped at yours. It can&rsquo;t approve, grant knowledge access, change other agents or invite people.</span>
                    </fieldset>

                    <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
                        <legend className="mb-1 text-sm font-medium text-ink-2">Channels</legend>
                        <Radio checked={!limit} onChange={() => setLimit(false)} label="All the channels I am in" />
                        <Radio checked={limit} onChange={() => setLimit(true)} label="Only these channels" />
                        {limit && (
                            <div className="flex flex-wrap gap-2 pl-7">
                                {channels.map((c) => {
                                    const on = form.data.channel_ids.includes(c.id);

                                    return (
                                        <label key={c.id} className={cn('flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-[13px]', on ? 'border-brand bg-brand-soft text-brand-hover' : 'border-line')}>
                                            <input type="checkbox" className="sr-only" checked={on} onChange={() => toggle('channel_ids', c.id)} />
                                            <span className="text-ink-4">#</span>{c.name}
                                            {c.visibility === 'private' && <Pill>private</Pill>}
                                        </label>
                                    );
                                })}
                            </div>
                        )}
                        {form.errors.channel_ids && <span className="text-xs text-danger">{form.errors.channel_ids}</span>}
                    </fieldset>

                    <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
                        <legend className="mb-1 text-sm font-medium text-ink-2">When it posts</legend>
                        <Radio checked={form.data.post_mode === 'direct'} onChange={() => form.setData('post_mode', 'direct')} label="Direct" hint="Posts go out as soon as it sends them." />
                        <Radio checked={form.data.post_mode === 'draft'} onChange={() => form.setData('post_mode', 'draft')} label="Draft for me" hint="Drafts wait in your Needs you inbox for one-tap send." />
                    </fieldset>

                    <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
                        <legend className="mb-1 text-sm font-medium text-ink-2">Who can wake it</legend>
                        <Radio checked={form.data.wake_policy === 'principal'} onChange={() => form.setData('wake_policy', 'principal')} label="Only me" />
                        <Radio checked={form.data.wake_policy === 'named'} onChange={() => form.setData('wake_policy', 'named')} label="Me and named people" />
                        {form.data.wake_policy === 'named' && (
                            <div className="flex flex-wrap gap-2 pl-7">
                                {people.map((p) => {
                                    const on = form.data.wake_member_ids.includes(p.member_id);

                                    return (
                                        <label key={p.member_id} className={cn('flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 text-[13px]', on ? 'border-brand bg-brand-soft text-brand-hover' : 'border-line')}>
                                            <input type="checkbox" className="sr-only" checked={on} onChange={() => toggle('wake_member_ids', p.member_id)} />
                                            {p.name}
                                        </label>
                                    );
                                })}
                                {people.length === 0 && <span className="text-[13px] text-ink-3">There is nobody else to add yet.</span>}
                            </div>
                        )}
                    </fieldset>

                    <div>
                        <Button type="submit" disabled={form.processing}>Create and connect</Button>
                    </div>
                </form>
            </div>
        </>
    );
}

function Radio({ checked, onChange, label, hint }: { checked: boolean; onChange: () => void; label: string; hint?: string }) {
    return (
        <label className="flex cursor-pointer items-start gap-2.5 text-sm">
            <input type="radio" checked={checked} onChange={onChange} className="mt-1 size-4 accent-[var(--brand)]" />
            <span className="flex flex-col"><span>{label}</span>{hint && <span className="text-xs text-ink-3">{hint}</span>}</span>
        </label>
    );
}
