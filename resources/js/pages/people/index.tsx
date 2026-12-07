import { Head, Link, router, useForm } from '@inertiajs/react';
import { Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { PageHeader } from '@/components/workspace/page-header';
import { PushToggle } from '@/components/workspace/push-toggle';
import { timeAgo } from '@/components/workspace/agent-status';
import type { MemberCard } from '@/types';

type Person = {
    id: number;
    member: MemberCard | null;
    name: string;
    email: string | null;
    role: 'owner' | 'member' | 'guest';
    can_build_agents: boolean;
    joined_at: string | null;
    last_login_at: string | null;
    is_me: boolean;
};
type Invitation = {
    id: number;
    email: string;
    role: string;
    channel_ids: number[] | null;
    invited_by: string | null;
    expires_at: string;
};

type Props = {
    people: Person[];
    invitations: Invitation[];
    channels: { id: number; name: string; visibility: string }[];
    can_invite_members: boolean;
    can_manage: boolean;
    agents_count: number;
    on_behalf_count: number;
};

export default function PeopleIndex({ people, invitations, channels, can_invite_members, can_manage, agents_count, on_behalf_count }: Props) {
    const form = useForm<{ email: string; role: string; channel_ids: number[] }>({
        email: '',
        role: can_invite_members ? 'member' : 'guest',
        channel_ids: [],
    });
    const channelName = (id: number) => channels.find((c) => c.id === id)?.name ?? `#${id}`;

    return (
        <>
            <Head title="People" />
            <PageHeader
                title="People"
                subtitle={`${people.length} ${people.length === 1 ? 'person' : 'people'}`}
                actions={
                    <>
                        <Link href="/people/me/on-behalf" className="inline-flex min-h-9 items-center rounded-lg border border-line-strong px-3.5 text-[13px] font-medium hover:bg-hover">
                            Sent on your behalf{on_behalf_count > 0 && ` (${on_behalf_count})`}
                        </Link>
                        <Link href="/agents" className="inline-flex min-h-9 items-center rounded-lg border border-line-strong px-3.5 text-[13px] font-medium hover:bg-hover">
                            {agents_count} {agents_count === 1 ? 'agent' : 'agents'}
                        </Link>
                    </>
                }
            />
            <div className="mx-auto flex w-full max-w-4xl flex-col gap-8 px-4 py-6 sm:px-6">
                <ul className="flex flex-col divide-y divide-line overflow-hidden rounded-xl border border-line bg-white dark:bg-card">
                    {people.map((p) => (
                        <li key={p.id} id={`user-${p.id}`} className="flex flex-wrap items-center gap-3 px-4 py-3">
                            {p.member && <MemberAvatar member={p.member} size="md" />}
                            <div className="flex min-w-[160px] flex-1 flex-col">
                                <span className="text-sm font-semibold">
                                    {p.name}
                                    {p.is_me && <span className="ml-2 text-xs font-normal text-ink-3">you</span>}
                                </span>
                                <span className="text-xs text-ink-3">
                                    {p.email ? `${p.email} · ` : ''}Joined {p.joined_at ? new Date(p.joined_at).toLocaleDateString() : '—'} ·{' '}
                                    {p.last_login_at ? `last sign-in ${timeAgo(p.last_login_at)}` : 'never signed in'}
                                </span>
                            </div>
                            {can_manage && p.role !== 'owner' ? (
                                <div className="flex items-center gap-3">
                                    <select
                                        aria-label={`Role of ${p.name}`}
                                        value={p.role}
                                        onChange={(e) => router.patch(`/people/${p.id}`, { role: e.target.value }, { preserveScroll: true })}
                                        className="min-h-9 rounded-lg border border-line-strong bg-white px-2 text-[13px] dark:bg-card"
                                    >
                                        <option value="member">Member</option>
                                        <option value="guest">Guest</option>
                                    </select>
                                    <label className="flex items-center gap-1.5 text-xs text-ink-2">
                                        <input
                                            type="checkbox"
                                            checked={p.can_build_agents}
                                            disabled={p.role === 'guest'}
                                            onChange={(e) => router.patch(`/people/${p.id}`, { can_build_agents: e.target.checked }, { preserveScroll: true })}
                                        />
                                        Can build agents
                                    </label>
                                    <button
                                        type="button"
                                        aria-label={`Remove ${p.name}`}
                                        onClick={() => {
                                            if (window.confirm(`Remove ${p.name}? Their sessions end immediately.`)) {
                                                router.delete(`/people/${p.id}`, { preserveScroll: true });
                                            }
                                        }}
                                        className="rounded-lg p-2 text-ink-3 hover:bg-danger-soft hover:text-danger"
                                    >
                                        <Trash2 className="size-4" />
                                    </button>
                                </div>
                            ) : (
                                <span className="rounded-full bg-[#EDEFF3] px-2.5 py-0.5 text-xs font-semibold text-ink-2 capitalize dark:bg-hover">
                                    {p.role}
                                </span>
                            )}
                        </li>
                    ))}
                </ul>

                <section aria-labelledby="invite-h" className="flex flex-col gap-3">
                    <h2 id="invite-h" className="m-0 font-display text-base font-semibold">
                        Invite by email
                    </h2>
                    <form
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.post('/people/invitations', { preserveScroll: true, onSuccess: () => form.reset('email', 'channel_ids') });
                        }}
                        className="flex flex-col gap-4 rounded-xl border border-line bg-white p-4 dark:bg-card"
                    >
                        <div className="flex flex-wrap gap-3">
                            <div className="flex min-w-[220px] flex-1 flex-col gap-1.5">
                                <label htmlFor="invite-email" className="text-xs font-semibold">Email</label>
                                <input
                                    id="invite-email"
                                    type="email"
                                    required
                                    value={form.data.email}
                                    onChange={(e) => form.setData('email', e.target.value)}
                                    className="min-h-10 rounded-lg border border-line-strong bg-transparent px-3 text-sm outline-none focus:border-brand"
                                />
                                <InputError message={form.errors.email} />
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="invite-role" className="text-xs font-semibold">Role</label>
                                <select
                                    id="invite-role"
                                    value={form.data.role}
                                    onChange={(e) => form.setData('role', e.target.value)}
                                    className="min-h-10 rounded-lg border border-line-strong bg-white px-2 text-sm dark:bg-card"
                                >
                                    {can_invite_members && <option value="member">Member (whole workspace)</option>}
                                    <option value="guest">Guest (chosen channels only)</option>
                                </select>
                                <InputError message={form.errors.role} />
                            </div>
                        </div>
                        <fieldset className="flex flex-col gap-2">
                            <legend className="mb-1 text-xs font-semibold">
                                {form.data.role === 'guest' ? 'Channels (required)' : 'Limit to channels (optional; empty = all open channels)'}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {channels.map((c) => {
                                    const on = form.data.channel_ids.includes(c.id);

                                    return (
                                        <label key={c.id} className="flex cursor-pointer items-center gap-1.5 rounded-full border border-line-strong px-3 py-1 text-[13px] has-[:checked]:border-brand has-[:checked]:bg-brand-soft">
                                            <input
                                                type="checkbox"
                                                className="sr-only"
                                                checked={on}
                                                onChange={() =>
                                                    form.setData('channel_ids', on ? form.data.channel_ids.filter((x) => x !== c.id) : [...form.data.channel_ids, c.id])
                                                }
                                            />
                                            #{c.name}
                                        </label>
                                    );
                                })}
                            </div>
                            <InputError message={form.errors.channel_ids} />
                        </fieldset>
                        <div>
                            <button
                                type="submit"
                                disabled={form.processing}
                                className="min-h-10 rounded-lg bg-brand px-5 text-sm font-semibold text-white hover:bg-brand-hover disabled:opacity-60"
                            >
                                Send invitation
                            </button>
                            <p className="mt-2 mb-0 text-xs text-ink-3">The link is single-use and expires after 7 days.</p>
                        </div>
                    </form>

                    {invitations.length > 0 && (
                        <ul className="flex flex-col divide-y divide-line overflow-hidden rounded-xl border border-line bg-white dark:bg-card">
                            {invitations.map((i) => (
                                <li key={i.id} className="flex flex-wrap items-center gap-3 px-4 py-2.5 text-sm">
                                    <span className="min-w-[200px] flex-1">
                                        <span className="font-medium">{i.email}</span>{' '}
                                        <span className="text-xs text-ink-3">
                                            {i.role}
                                            {i.channel_ids ? ` · ${i.channel_ids.map((id) => '#' + channelName(id)).join(', ')}` : ' · whole workspace'}
                                            {i.invited_by && ` · by ${i.invited_by}`}
                                        </span>
                                    </span>
                                    <span className="text-xs text-ink-3">expires {new Date(i.expires_at).toLocaleDateString()}</span>
                                    <button
                                        type="button"
                                        className="text-xs text-ink-3 hover:text-danger"
                                        onClick={() => router.delete(`/people/invitations/${i.id}`, { preserveScroll: true })}
                                    >
                                        Revoke
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                <PushToggle />
            </div>
        </>
    );
}
