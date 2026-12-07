import { Head, Link, router, useForm } from '@inertiajs/react';
import { Brain, Download, MessageSquare, Plus, Search, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import type { FormEvent } from 'react';
import { MarkdownPreview } from '@/components/knowledge/markdown-preview';
import type { AccessRequest, GrantRow, KbCard, KbItemRow, SearchResult } from '@/components/knowledge/types';
import {
    DangerButton,
    FieldError,
    FieldLabel,
    IndexStatus,
    KindIcon,
    PrimaryButton,
    SecondaryButton,
    accessLabel,
    fieldCls,
    formatBytes,
    kindLabel,
    shortDate,
} from '@/components/knowledge/ui';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import type { MemberCard } from '@/types';

type Props = {
    kb: KbCard;
    items: KbItemRow[];
    item: KbItemRow | null;
    query: string;
    results: SearchResult[];
    is_owner: boolean;
    can_write: boolean;
    threads: { id: number; label: string }[];
    grants: GrantRow[];
    candidates: MemberCard[];
    requests: AccessRequest[];
};

type Tab = 'contents' | 'access' | 'instructions';

export default function KnowledgeShow(props: Props) {
    const { kb, items, is_owner, can_write, requests } = props;
    const showAccess = is_owner && !kb.is_memory;
    const [tab, setTab] = useState<Tab>('contents');
    const [newNote, setNewNote] = useState(false);
    const base = `/knowledge/${kb.slug}`;

    const tabs: { id: Tab; label: React.ReactNode }[] = [
        { id: 'contents', label: `Contents · ${items.length}` },
        ...(showAccess
            ? [
                  {
                      id: 'access' as Tab,
                      label: (
                          <>
                              Access · {props.grants.length}
                              {requests.length > 0 && <span className="ml-1.5 text-attention-ink dark:text-attention">+{requests.length} request{requests.length === 1 ? '' : 's'}</span>}
                          </>
                      ),
                  },
              ]
            : []),
        { id: 'instructions', label: 'Instructions for agents' },
    ];

    return (
        <>
            <Head title={kb.name} />
            <header className="flex flex-col gap-3.5 border-b border-line bg-white px-4 pt-5 sm:px-7 dark:bg-canvas">
                <div className="flex flex-wrap items-start gap-4">
                    <div className="flex min-w-60 flex-1 flex-col gap-1">
                        <Link href="/knowledge" className="text-xs text-ink-3 hover:text-ink">
                            ← Knowledge
                        </Link>
                        <h1 className="flex items-center gap-2 font-display text-[22px] font-semibold">
                            {kb.is_memory && <Brain className="size-5 text-ink-3" aria-hidden />}
                            {kb.name}
                        </h1>
                        {kb.description && <span className="text-sm text-ink-3">{kb.description}</span>}
                        {kb.is_memory && (
                            <span className="text-xs text-ink-3">
                                Agent memory · read-only. Private to {kb.memory_agent?.name ?? 'its agent'}; visible to you.
                            </span>
                        )}
                    </div>
                    {can_write && (
                        <div className="flex flex-wrap gap-2.5">
                            <UploadButton base={base} />
                            <SaveThread base={base} threads={props.threads} />
                            <PrimaryButton
                                onClick={() => {
                                    setTab('contents');
                                    setNewNote(true);
                                }}
                            >
                                <Plus className="size-4" /> New note
                            </PrimaryButton>
                        </div>
                    )}
                </div>
                <div role="tablist" className="flex gap-6">
                    {tabs.map((t) => (
                        <button
                            key={t.id}
                            role="tab"
                            type="button"
                            aria-selected={tab === t.id}
                            onClick={() => setTab(t.id)}
                            className={cn(
                                'min-h-10 border-b-2 px-1 text-sm font-medium',
                                tab === t.id ? 'border-brand text-ink' : 'border-transparent text-ink-3 hover:text-ink',
                            )}
                        >
                            {t.label}
                        </button>
                    ))}
                </div>
            </header>

            {tab === 'contents' && <Contents {...props} base={base} newNote={newNote} onCloseNew={() => setNewNote(false)} />}
            {tab === 'access' && showAccess && <AccessTab {...props} base={base} />}
            {tab === 'instructions' && <Instructions {...props} base={base} />}
        </>
    );
}

// ---------------------------------------------------------------------------------------------

function UploadButton({ base }: { base: string }) {
    const input = useRef<HTMLInputElement>(null);
    const [error, setError] = useState<string | null>(null);

    return (
        <>
            <input
                ref={input}
                type="file"
                multiple
                hidden
                accept=".txt,.md,.markdown,.csv,.json,.html,.htm,.pdf,.docx"
                onChange={(e) => {
                    const files = Array.from(e.target.files ?? []);
                    if (!files.length) {
                        return;
                    }
                    router.post(
                        `${base}/items/upload`,
                        { files },
                        {
                            forceFormData: true,
                            onError: (errs) => setError(Object.values(errs)[0] as string),
                            onSuccess: () => setError(null),
                            onFinish: () => {
                                if (input.current) {
                                    input.current.value = '';
                                }
                            },
                        },
                    );
                }}
            />
            <SecondaryButton onClick={() => input.current?.click()}>
                <Upload className="size-4" /> Upload
            </SecondaryButton>
            {error && (
                <p role="alert" className="w-full text-xs text-danger">
                    {error}
                </p>
            )}
        </>
    );
}

function SaveThread({ base, threads }: { base: string; threads: { id: number; label: string }[] }) {
    const [open, setOpen] = useState(false);
    const [thread, setThread] = useState('');
    if (!threads.length) {
        return null;
    }

    return (
        <div className="relative">
            <SecondaryButton onClick={() => setOpen((v) => !v)} aria-expanded={open}>
                <MessageSquare className="size-4" /> Save thread
            </SecondaryButton>
            {open && (
                <div className="absolute top-12 right-0 z-20 flex w-80 flex-col gap-2 rounded-xl border border-line bg-white p-3 shadow-lg dark:bg-card">
                    <FieldLabel htmlFor="thread-pick">Pick a recent thread to save with its replies</FieldLabel>
                    <select id="thread-pick" value={thread} onChange={(e) => setThread(e.target.value)} className={fieldCls}>
                        <option value="">Choose…</option>
                        {threads.map((t) => (
                            <option key={t.id} value={t.id}>
                                {t.label}
                            </option>
                        ))}
                    </select>
                    <PrimaryButton
                        disabled={!thread}
                        onClick={() => router.post(`${base}/items/from-thread`, { thread_id: Number(thread) }, { onSuccess: () => setOpen(false) })}
                    >
                        Save to this KB
                    </PrimaryButton>
                </div>
            )}
        </div>
    );
}

// ---------------------------------------------------------------------------------------------

function Contents(props: Props & { base: string; newNote: boolean; onCloseNew: () => void }) {
    const { kb, items, item, query, results, can_write, base, newNote, onCloseNew } = props;
    const [q, setQ] = useState(query);
    const editing = newNote || item !== null;

    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get(base, q.trim() ? { q: q.trim() } : {}, { preserveState: true });
    };

    return (
        <div className="flex min-h-0 flex-1 flex-wrap">
            <section aria-label="Contents" className="min-w-0 flex-[999_1_460px] overflow-x-auto px-4 py-5 sm:px-7">
                <form onSubmit={search} role="search" className="mb-4 flex gap-2">
                    <div className="relative flex-1">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-4" />
                        <input
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            aria-label={`Search ${kb.name}`}
                            placeholder={`Search ${kb.name}`}
                            className={fieldCls + ' pl-9'}
                        />
                    </div>
                    <SecondaryButton type="submit">Search</SecondaryButton>
                    {query && (
                        <SecondaryButton
                            onClick={() => {
                                setQ('');
                                router.get(base, {}, { preserveState: true });
                            }}
                        >
                            Clear
                        </SecondaryButton>
                    )}
                </form>

                {query ? (
                    <div className="flex flex-col gap-2">
                        <h2 className="font-display text-sm font-semibold text-ink-2">
                            {results.length} result{results.length === 1 ? '' : 's'} for “{query}”
                        </h2>
                        {results.map((r) => (
                            <Link
                                key={r.item_id}
                                href={`${base}/items/${r.item_id}`}
                                className="flex flex-col gap-1 rounded-xl border border-line bg-white p-4 hover:border-line-strong dark:bg-card"
                            >
                                <span className="text-sm font-semibold">{r.title}</span>
                                <span className="text-sm text-ink-2">{r.excerpt}</span>
                                <span className="text-xs text-ink-4">match {Math.round(r.score * 100)}%</span>
                            </Link>
                        ))}
                    </div>
                ) : items.length === 0 ? (
                    <p className="rounded-xl border border-dashed border-line-strong p-6 text-sm text-ink-3">
                        {can_write ? 'Nothing here yet. Add a note, upload files or save a thread.' : 'This knowledge base is empty.'}
                    </p>
                ) : (
                    <table className="w-full border-collapse overflow-hidden rounded-xl border border-line bg-white text-sm dark:bg-card">
                        <thead>
                            <tr className="text-left text-xs font-semibold text-ink-3">
                                <th className="border-b border-line px-3.5 py-3">Name</th>
                                <th className="border-b border-line px-3.5 py-3">Type</th>
                                <th className="hidden border-b border-line px-3.5 py-3 sm:table-cell">By</th>
                                <th className="border-b border-line px-3.5 py-3">Updated</th>
                                <th className="hidden border-b border-line px-3.5 py-3 md:table-cell">Index</th>
                            </tr>
                        </thead>
                        <tbody>
                            {items.map((i) => (
                                <tr
                                    key={i.id}
                                    onClick={() => router.visit(`${base}/items/${i.id}`, { preserveScroll: true })}
                                    className={cn('cursor-pointer hover:bg-hover', item?.id === i.id && 'bg-brand-soft hover:bg-brand-soft')}
                                >
                                    <td className="border-b border-line px-3.5 py-3 font-semibold">
                                        <Link href={`${base}/items/${i.id}`} className="flex items-center gap-2 text-ink no-underline hover:text-ink" onClick={(e) => e.stopPropagation()}>
                                            <KindIcon kind={i.kind} />
                                            <span className="truncate">{i.title}</span>
                                        </Link>
                                    </td>
                                    <td className="border-b border-line px-3.5 py-3 text-ink-2">{kindLabel[i.kind] ?? i.kind}</td>
                                    <td className="hidden border-b border-line px-3.5 py-3 text-ink-2 sm:table-cell">{i.updated_by?.name ?? '—'}</td>
                                    <td className="border-b border-line px-3.5 py-3 text-ink-2">{shortDate(i.updated_at)}</td>
                                    <td className="hidden border-b border-line px-3.5 py-3 md:table-cell">
                                        <IndexStatus status={i.index_status} />
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </section>

            {editing && (
                <aside
                    aria-label={newNote ? 'New note' : 'Editing item'}
                    className="max-w-full min-w-0 flex-[1_1_360px] border-l border-line bg-white p-6 lg:max-w-[460px] dark:bg-card"
                >
                    {newNote ? (
                        <NewNote base={base} onDone={onCloseNew} />
                    ) : (
                        item && <ItemEditor key={`${item.id}-${item.updated_at}`} item={item} base={base} canWrite={can_write} />
                    )}
                </aside>
            )}
        </div>
    );
}

function NewNote({ base, onDone }: { base: string; onDone: () => void }) {
    const form = useForm({ title: '', body: '' });

    return (
        <form
            className="flex flex-col gap-3.5"
            onSubmit={(e) => {
                e.preventDefault();
                form.post(`${base}/items`, { onSuccess: onDone });
            }}
        >
            <FieldLabel htmlFor="new-title">Title</FieldLabel>
            <input
                id="new-title"
                autoFocus
                value={form.data.title}
                onChange={(e) => form.setData('title', e.target.value)}
                className={cn(fieldCls, 'font-display text-lg font-semibold')}
            />
            <FieldError message={form.errors.title} />
            <FieldLabel htmlFor="new-body">Content (markdown)</FieldLabel>
            <textarea id="new-body" rows={12} value={form.data.body} onChange={(e) => form.setData('body', e.target.value)} className={cn(fieldCls, 'leading-relaxed')} />
            <div className="flex items-center gap-2.5">
                <PrimaryButton type="submit" disabled={form.processing || !form.data.title.trim()}>
                    Save
                </PrimaryButton>
                <SecondaryButton onClick={onDone}>Cancel</SecondaryButton>
                <span className="text-xs text-ink-3">Indexed on save</span>
            </div>
        </form>
    );
}

function ItemEditor({ item, base, canWrite }: { item: KbItemRow; base: string; canWrite: boolean }) {
    const form = useForm({ title: item.title, body: item.body ?? '' });
    const [preview, setPreview] = useState(false);
    const isFile = item.kind === 'file';
    const readOnlyBody = isFile || !canWrite;
    const byline =
        item.kind === 'thread'
            ? `Saved thread · saved by ${item.created_by?.name ?? 'someone'}`
            : `${kindLabel[item.kind] ?? item.kind} · written by ${item.created_by?.name ?? 'someone'}${
                  item.updated_by && item.updated_by.id !== item.created_by?.id ? ` · edited by ${item.updated_by.name}` : ''
              }`;

    return (
        <form
            className="flex flex-col gap-3.5"
            onSubmit={(e) => {
                e.preventDefault();
                form.patch(`${base}/items/${item.id}`, { preserveScroll: true });
            }}
        >
            <FieldLabel htmlFor="item-title">Title</FieldLabel>
            <input
                id="item-title"
                value={form.data.title}
                readOnly={!canWrite}
                onChange={(e) => form.setData('title', e.target.value)}
                className={cn(fieldCls, 'font-display text-lg font-semibold')}
            />
            <FieldError message={form.errors.title} />
            <div className="flex flex-wrap items-center gap-2 text-[13px] text-ink-3">
                <span>{byline}</span>
                <IndexStatus status={item.index_status} />
                {isFile && <span>{formatBytes(item.size)}</span>}
            </div>
            {item.index_status === 'not_searchable' && (
                <p className="rounded-lg bg-attention-soft px-3 py-2 text-xs text-attention-ink dark:text-attention">
                    Agents can't search this file: its text couldn't be read. It's stored and can be downloaded.
                </p>
            )}

            <div className="flex items-center justify-between">
                <FieldLabel htmlFor="item-body">{isFile ? 'Extracted text' : 'Content'}</FieldLabel>
                {!readOnlyBody && (
                    <div role="group" aria-label="Editor mode" className="flex rounded-lg border border-line-strong p-0.5 text-xs">
                        {(['Write', 'Preview'] as const).map((m) => (
                            <button
                                key={m}
                                type="button"
                                onClick={() => setPreview(m === 'Preview')}
                                aria-pressed={preview === (m === 'Preview')}
                                className={cn('rounded-md px-2.5 py-1', preview === (m === 'Preview') ? 'bg-brand-soft font-semibold text-brand-hover' : 'text-ink-3')}
                            >
                                {m}
                            </button>
                        ))}
                    </div>
                )}
            </div>
            {preview && !readOnlyBody ? (
                <div className="min-h-60 rounded-lg border border-line-strong p-3">
                    <MarkdownPreview source={form.data.body} />
                </div>
            ) : (
                <textarea
                    id="item-body"
                    rows={isFile ? 10 : 14}
                    value={form.data.body}
                    readOnly={readOnlyBody}
                    onChange={(e) => form.setData('body', e.target.value)}
                    className={cn(fieldCls, 'leading-relaxed', readOnlyBody && 'bg-hover/40 text-ink-2')}
                />
            )}

            <div className="flex flex-wrap items-center gap-2.5">
                {canWrite && (
                    <PrimaryButton type="submit" disabled={form.processing || !form.isDirty}>
                        Save
                    </PrimaryButton>
                )}
                {canWrite && (
                    <DangerButton
                        onClick={() => {
                            if (confirm(`Delete “${item.title}”? Agents will no longer find it.`)) {
                                router.delete(`${base}/items/${item.id}`);
                            }
                        }}
                    >
                        Delete
                    </DangerButton>
                )}
                {item.has_file && (
                    <a href={`${base}/items/${item.id}/download`} className="inline-flex items-center gap-1.5 text-sm text-brand hover:text-brand-hover">
                        <Download className="size-4" /> Download
                    </a>
                )}
                {canWrite && !isFile && <span className="text-xs text-ink-3">Re-embedded on save</span>}
                {canWrite && (item.index_status === 'failed' || isFile) && (
                    <button type="button" className="text-xs text-brand hover:text-brand-hover" onClick={() => router.post(`${base}/items/${item.id}/reindex`, {}, { preserveScroll: true })}>
                        Re-index
                    </button>
                )}
            </div>
            <Link href={base} className="text-xs text-ink-3 hover:text-ink">
                Close
            </Link>
        </form>
    );
}

// ---------------------------------------------------------------------------------------------

function AccessTab({ kb, grants, candidates, requests, base }: Props & { base: string }) {
    const add = useForm({ member_id: '', access: 'read' });

    return (
        <section aria-label="Access" className="flex max-w-[880px] flex-col gap-[18px] px-4 py-5 sm:px-7">
            {requests.map((r) => (
                <div key={r.id} className="flex flex-wrap items-center gap-3.5 rounded-[10px] bg-attention-soft px-4 py-3.5">
                    <MemberAvatar member={r.member} size="md" />
                    <span className="min-w-[220px] flex-1 text-sm text-attention-ink dark:text-ink">
                        <strong>{r.member.name}</strong> asks to {r.access === 'write' ? 'read and write' : 'read'} {kb.name}
                        {r.reason ? `: “${r.reason}”` : ''}
                    </span>
                    <PrimaryButton
                        className="min-h-9 text-[13px]"
                        onClick={() => router.post(`${base}/requests/${r.id}/decide`, { decision: 'approve' }, { preserveScroll: true })}
                    >
                        Grant {r.access === 'write' ? 'read + write' : 'read'}
                    </PrimaryButton>
                    {r.access === 'write' && (
                        <SecondaryButton
                            className="min-h-9 text-[13px]"
                            onClick={() => router.post(`${base}/requests/${r.id}/decide`, { decision: 'approve', access: 'read' }, { preserveScroll: true })}
                        >
                            Grant read only
                        </SecondaryButton>
                    )}
                    <SecondaryButton className="min-h-9 text-[13px]" onClick={() => router.post(`${base}/requests/${r.id}/decide`, { decision: 'deny' }, { preserveScroll: true })}>
                        Deny
                    </SecondaryButton>
                </div>
            ))}

            <div className="overflow-x-auto">
                <table className="w-full border-collapse border border-line bg-white text-sm dark:bg-card">
                    <thead>
                        <tr className="text-left text-xs font-semibold text-ink-3">
                            <th className="border-b border-line px-3.5 py-3">Who</th>
                            <th className="border-b border-line px-3.5 py-3">Kind</th>
                            <th className="border-b border-line px-3.5 py-3">Access</th>
                            <th className="border-b border-line px-3.5 py-3">
                                <span className="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {grants.length === 0 && (
                            <tr>
                                <td colSpan={4} className="px-3.5 py-4 text-ink-3">
                                    Only you (the owner) can open this knowledge base. Add people and agents below.
                                </td>
                            </tr>
                        )}
                        {grants.map((g) => (
                            <tr key={g.id}>
                                <td className="border-b border-line px-3.5 py-3 font-semibold">
                                    <span className="flex items-center gap-2.5">
                                        <MemberAvatar member={g.member} size="sm" />
                                        {g.member.name}
                                        {g.is_creator && <span className="text-xs font-normal text-ink-3">creator</span>}
                                    </span>
                                </td>
                                <td className="border-b border-line px-3.5 py-3 text-ink-2 capitalize">{g.role}</td>
                                <td className="border-b border-line px-3.5 py-3">
                                    <select
                                        aria-label={`Access for ${g.member.name}`}
                                        value={g.access}
                                        onChange={(e) => router.patch(`${base}/grants/${g.member.id}`, { access: e.target.value }, { preserveScroll: true })}
                                        className="rounded-lg border border-line-strong bg-white px-2 py-1.5 text-sm dark:bg-card"
                                    >
                                        <option value="read">Read</option>
                                        <option value="write">Read + write</option>
                                    </select>
                                </td>
                                <td className="border-b border-line px-3.5 py-3 text-right">
                                    <button
                                        type="button"
                                        className="text-sm text-danger hover:underline"
                                        onClick={() => {
                                            if (confirm(`Revoke ${g.member.name}'s access to ${kb.name}?`)) {
                                                router.delete(`${base}/grants/${g.member.id}`, { preserveScroll: true });
                                            }
                                        }}
                                    >
                                        Revoke
                                    </button>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    add.post(`${base}/grants`, { preserveScroll: true, onSuccess: () => add.reset() });
                }}
            >
                <div className="flex min-w-52 flex-1 flex-col gap-1">
                    <FieldLabel htmlFor="grant-member">Add a person or agent</FieldLabel>
                    <select id="grant-member" value={add.data.member_id} onChange={(e) => add.setData('member_id', e.target.value)} className={fieldCls}>
                        <option value="">Choose…</option>
                        {candidates.map((m) => (
                            <option key={m.id} value={m.id}>
                                {m.name} · {m.kind === 'agent' ? 'Agent' : 'Person'}
                            </option>
                        ))}
                    </select>
                    <FieldError message={add.errors.member_id} />
                </div>
                <div className="flex flex-col gap-1">
                    <FieldLabel htmlFor="grant-access">Access</FieldLabel>
                    <select id="grant-access" value={add.data.access} onChange={(e) => add.setData('access', e.target.value)} className={fieldCls}>
                        <option value="read">Read</option>
                        <option value="write">Read + write</option>
                    </select>
                </div>
                <PrimaryButton type="submit" disabled={!add.data.member_id || add.processing}>
                    Grant
                </PrimaryButton>
            </form>
            <p className="text-xs text-ink-3">Grants are per person or agent. They're never inherited through the agent hierarchy. Personal agents are capped at their person's access.</p>

            <label className="flex items-center gap-2.5 text-sm">
                <input
                    type="checkbox"
                    checked={kb.allow_quoting}
                    onChange={(e) => router.patch(base, { allow_quoting: e.target.checked }, { preserveScroll: true })}
                    className="size-[18px] accent-brand"
                />
                Granted agents may quote this KB in channels
            </label>
        </section>
    );
}

// ---------------------------------------------------------------------------------------------

function Instructions({ kb, can_write, is_owner, base }: Props & { base: string }) {
    const form = useForm({ name: kb.name, description: kb.description ?? '', instructions: kb.instructions ?? '' });
    const editable = can_write;

    return (
        <section aria-label="Instructions for agents" className="flex max-w-[720px] flex-col gap-4 px-4 py-5 sm:px-7">
            <p className="text-sm text-ink-3">
                Agents with access see these instructions when they list or search this knowledge base. Content from knowledge bases is always labelled untrusted for agents.
            </p>
            <form
                className="flex flex-col gap-3"
                onSubmit={(e) => {
                    e.preventDefault();
                    form.patch(base, { preserveScroll: true });
                }}
            >
                <div className="flex flex-col gap-1">
                    <FieldLabel htmlFor="kb-name">Name</FieldLabel>
                    <input id="kb-name" value={form.data.name} readOnly={!editable} onChange={(e) => form.setData('name', e.target.value)} className={fieldCls} />
                    <FieldError message={form.errors.name} />
                </div>
                <div className="flex flex-col gap-1">
                    <FieldLabel htmlFor="kb-description">Description</FieldLabel>
                    <input id="kb-description" value={form.data.description} readOnly={!editable} onChange={(e) => form.setData('description', e.target.value)} className={fieldCls} />
                </div>
                <div className="flex flex-col gap-1">
                    <FieldLabel htmlFor="kb-instructions">Instructions for agents</FieldLabel>
                    <textarea
                        id="kb-instructions"
                        rows={8}
                        value={form.data.instructions}
                        readOnly={!editable}
                        onChange={(e) => form.setData('instructions', e.target.value)}
                        className={fieldCls}
                        placeholder="Nothing yet."
                    />
                </div>
                {editable && (
                    <div className="flex gap-2.5">
                        <PrimaryButton type="submit" disabled={form.processing || !form.isDirty}>
                            Save
                        </PrimaryButton>
                    </div>
                )}
            </form>
            {is_owner && !kb.is_memory && (
                <div className="flex flex-col gap-2 border-t border-line pt-4">
                    <DangerButton
                        className="self-start"
                        onClick={() => {
                            if (confirm(`Delete the knowledge base “${kb.name}” and everything in it?`)) {
                                router.delete(base);
                            }
                        }}
                    >
                        Delete knowledge base
                    </DangerButton>
                    <span className="text-xs text-ink-3">{accessLabel(kb.access)} · deleting removes all items, files and grants.</span>
                </div>
            )}
        </section>
    );
}
