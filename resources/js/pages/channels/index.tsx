import { Head, Link, router } from '@inertiajs/react';
import { Hash, Lock, Plus } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/workspace/page-header';

type Row = {
    id: number;
    name: string;
    topic: string | null;
    visibility: 'open' | 'private';
    members_count: number;
    joined: boolean;
};

export default function ChannelsIndex({ channels, can_create }: { channels: Row[]; can_create: boolean }) {
    const [q, setQ] = useState('');
    const rows = channels.filter((c) => `${c.name} ${c.topic ?? ''}`.toLowerCase().includes(q.toLowerCase()));

    return (
        <>
            <Head title="Channels" />
            <PageHeader
                title="Channels"
                subtitle="Browse and join open channels"
                actions={
                    can_create && (
                        <Link
                            href="/channels/create"
                            className="inline-flex min-h-9 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-hover"
                        >
                            <Plus className="size-4" aria-hidden />
                            Create a channel
                        </Link>
                    )
                }
            />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 px-4 py-6 sm:px-6">
                <input
                    type="search"
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder="Search channels"
                    aria-label="Search channels"
                    className="min-h-10 rounded-lg border border-line-strong bg-white px-3 text-sm outline-none focus:border-brand dark:bg-card"
                />
                <ul className="flex flex-col divide-y divide-line overflow-hidden rounded-xl border border-line bg-white dark:bg-card">
                    {rows.length === 0 && <li className="px-4 py-6 text-center text-sm text-ink-3">No channels found.</li>}
                    {rows.map((c) => (
                        <li key={c.id} className="flex items-center gap-3 px-4 py-3">
                            <span className="text-ink-4">
                                {c.visibility === 'private' ? <Lock className="size-4" /> : <Hash className="size-4" />}
                            </span>
                            <Link href={`/channels/${c.id}`} className="flex min-w-0 flex-1 flex-col text-ink no-underline">
                                <span className="text-sm font-semibold">{c.name}</span>
                                <span className="truncate text-xs text-ink-3">
                                    {c.topic ? `${c.topic} · ` : ''}
                                    {c.members_count} {c.members_count === 1 ? 'member' : 'members'}
                                </span>
                            </Link>
                            {c.joined ? (
                                <span className="text-xs font-medium text-success">Joined</span>
                            ) : (
                                <button
                                    type="button"
                                    onClick={() => router.post(`/channels/${c.id}/join`)}
                                    className="min-h-8 rounded-lg border border-line-strong px-3 text-[13px] font-medium hover:bg-hover"
                                >
                                    Join
                                </button>
                            )}
                        </li>
                    ))}
                </ul>
            </div>
        </>
    );
}
