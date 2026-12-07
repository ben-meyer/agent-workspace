import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { jsonRequest } from '@/components/thread/api';
import type { ThreadMessage } from '@/components/thread/types';
import { formatClock, timeAgo } from '@/components/workspace/agent-status';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { PageHeader } from '@/components/workspace/page-header';

type Row = ThreadMessage & { channel_name: string };
type Paginated = { data: Row[]; prev_page_url: string | null; next_page_url: string | null; total: number };

export default function OnBehalf({ messages }: { messages: Paginated }) {
    const [editing, setEditing] = useState<number | null>(null);
    const [draft, setDraft] = useState('');
    const [error, setError] = useState<string | null>(null);

    const save = async (id: number) => {
        const res = await jsonRequest('PATCH', `/messages/${id}`, { body: draft });
        if (!res.ok) {
            return setError(res.error);
        }
        setEditing(null);
        setError(null);
        router.reload({ only: ['messages'] });
    };

    const remove = async (id: number) => {
        if (!window.confirm('Delete this message?')) {
            return;
        }
        const res = await jsonRequest('DELETE', `/messages/${id}`);
        if (res.ok) {
            router.reload({ only: ['messages'] });
        }
    };

    return (
        <>
            <Head title="Sent on your behalf" />
            <PageHeader title="Sent on your behalf" subtitle="Messages your personal agents posted as you" />
            <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 px-4 py-6 sm:px-6">
                {messages.data.length === 0 && (
                    <p className="rounded-xl border border-line bg-white px-4 py-8 text-center text-sm text-ink-3 dark:bg-card">
                        Nothing yet. When a personal agent posts for you, it shows up here.
                    </p>
                )}
                {messages.data.map((m) => (
                    <article key={m.id} className="flex gap-3 rounded-xl border border-line bg-white p-4 dark:bg-card">
                        <MemberAvatar member={m.author} size="md" />
                        <div className="flex min-w-0 flex-1 flex-col gap-1.5">
                            <div className="flex flex-wrap items-center gap-2 text-xs text-ink-3">
                                <span className="text-sm font-semibold text-ink">{m.author.name}</span>
                                <Link href={`/channels/${m.channel_id}${m.thread_id ? `/threads/${m.thread_id}` : ''}`} className="text-brand hover:text-brand-hover">
                                    {m.channel_name}
                                </Link>
                                <span title={m.created_at ?? ''}>
                                    {m.created_at ? `${timeAgo(m.created_at)} · ${formatClock(m.created_at)}` : ''}
                                </span>
                                {m.status === 'draft' && (
                                    <span className="rounded bg-attention-soft px-1.5 py-0.5 text-[11px] font-semibold text-attention">Draft</span>
                                )}
                            </div>
                            {editing === m.id ? (
                                <>
                                    <textarea value={draft} onChange={(e) => setDraft(e.target.value)} rows={3} aria-label="Edit message" className="rounded-lg border border-line-strong bg-transparent p-2.5 text-sm outline-none focus:border-brand" />
                                    {error && <p className="m-0 text-xs text-danger">{error}</p>}
                                    <div className="flex gap-2">
                                        <button type="button" onClick={() => save(m.id)} className="min-h-8 rounded-lg bg-brand px-3 text-[13px] font-semibold text-white">Save</button>
                                        <button type="button" onClick={() => setEditing(null)} className="min-h-8 rounded-lg border border-line-strong px-3 text-[13px]">Cancel</button>
                                    </div>
                                </>
                            ) : (
                                <>
                                    <p className="m-0 text-[15px] whitespace-pre-wrap">{m.body}</p>
                                    {m.kind === 'text' && (
                                        <div className="flex gap-3 text-[13px]">
                                            <button type="button" className="text-brand hover:text-brand-hover" onClick={() => { setEditing(m.id); setDraft(m.body); setError(null); }}>Edit</button>
                                            <button type="button" className="text-danger hover:underline" onClick={() => remove(m.id)}>Delete</button>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    </article>
                ))}
                <div className="flex justify-between text-sm">
                    {messages.prev_page_url ? <Link href={messages.prev_page_url} className="text-brand">Newer</Link> : <span />}
                    {messages.next_page_url ? <Link href={messages.next_page_url} className="text-brand">Older</Link> : <span />}
                </div>
            </div>
        </>
    );
}
