import { Head, Link, router, useForm } from '@inertiajs/react';
import { Brain, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import type { KbCard, SearchResult } from '@/components/knowledge/types';
import {
    FieldError,
    FieldLabel,
    PrimaryButton,
    SecondaryButton,
    accessLabel,
    fieldCls,
    shortDate,
} from '@/components/knowledge/ui';
import { PageHeader } from '@/components/workspace/page-header';

type Props = {
    knowledge_bases: KbCard[];
    memory_bases: KbCard[];
    can_create: boolean;
    is_owner: boolean;
    query: string;
    results: SearchResult[];
};

export default function KnowledgeIndex({ knowledge_bases, memory_bases, can_create, is_owner, query, results }: Props) {
    const [creating, setCreating] = useState(false);
    const [q, setQ] = useState(query);

    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get('/knowledge', q.trim() ? { q: q.trim() } : {}, { preserveState: true });
    };

    return (
        <>
            <Head title="Knowledge" />
            <PageHeader
                title="Knowledge"
                subtitle="Notes, files and saved threads your agents can search"
                actions={
                    can_create && (
                        <PrimaryButton onClick={() => setCreating((v) => !v)}>
                            <Plus className="size-4" /> New knowledge base
                        </PrimaryButton>
                    )
                }
            />

            <div className="flex max-w-5xl flex-col gap-6 px-4 py-5 sm:px-7">
                <form onSubmit={search} role="search" className="flex gap-2">
                    <div className="relative flex-1">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-ink-4" />
                        <input
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            aria-label="Search knowledge"
                            placeholder="Search everything you can access"
                            className={fieldCls + ' pl-9'}
                        />
                    </div>
                    <SecondaryButton type="submit">Search</SecondaryButton>
                </form>

                {creating && <CreateForm isOwner={is_owner} onDone={() => setCreating(false)} />}

                {query && (
                    <section aria-label="Search results" className="flex flex-col gap-2">
                        <h2 className="font-display text-sm font-semibold text-ink-2">
                            {results.length} result{results.length === 1 ? '' : 's'} for “{query}”
                        </h2>
                        {results.length === 0 && <p className="text-sm text-ink-3">Nothing matches in the knowledge bases you can access.</p>}
                        {results.map((r) => (
                            <Link
                                key={r.item_id}
                                href={`/knowledge/${r.kb_slug}/items/${r.item_id}`}
                                className="flex flex-col gap-1 rounded-xl border border-line bg-white p-4 hover:border-line-strong dark:bg-card"
                            >
                                <span className="text-sm font-semibold">{r.title}</span>
                                <span className="text-xs text-ink-3">{r.kb}</span>
                                <span className="text-sm text-ink-2">{r.excerpt}</span>
                            </Link>
                        ))}
                    </section>
                )}

                <section aria-label="Knowledge bases" className="flex flex-col gap-3">
                    <h2 className="font-display text-xs font-semibold tracking-[.06em] text-ink-3 uppercase">Knowledge bases</h2>
                    {knowledge_bases.length === 0 ? (
                        <p className="rounded-xl border border-dashed border-line-strong p-6 text-sm text-ink-3">
                            {can_create
                                ? 'No knowledge bases yet. Create one to give your agents something to work from.'
                                : "You don't have access to any knowledge bases yet. Ask the owner to grant you access."}
                        </p>
                    ) : (
                        <div className="grid gap-3 sm:grid-cols-2">
                            {knowledge_bases.map((kb) => (
                                <KbTile key={kb.id} kb={kb} />
                            ))}
                        </div>
                    )}
                </section>

                {memory_bases.length > 0 && (
                    <section aria-label="Agent memory" className="flex flex-col gap-3">
                        <h2 className="font-display text-xs font-semibold tracking-[.06em] text-ink-3 uppercase">Agent memory</h2>
                        <div className="grid gap-3 sm:grid-cols-2">
                            {memory_bases.map((kb) => (
                                <KbTile key={kb.id} kb={kb} />
                            ))}
                        </div>
                    </section>
                )}
            </div>
        </>
    );
}

function KbTile({ kb }: { kb: KbCard }) {
    return (
        <Link
            href={`/knowledge/${kb.slug}`}
            className="flex flex-col gap-2 rounded-xl border border-line bg-white p-4 transition-colors hover:border-line-strong dark:bg-card"
        >
            <div className="flex items-center gap-2">
                {kb.is_memory && <Brain className="size-4 text-ink-3" aria-hidden />}
                <span className="font-display text-base font-semibold">{kb.name}</span>
                {!!kb.pending_requests && (
                    <span className="ml-auto rounded-full bg-attention-soft px-2 py-0.5 text-xs font-semibold text-attention">
                        {kb.pending_requests} request{kb.pending_requests === 1 ? '' : 's'}
                    </span>
                )}
            </div>
            {kb.description && <p className="line-clamp-2 text-sm text-ink-3">{kb.description}</p>}
            <p className="mt-auto text-xs text-ink-3">
                {kb.items_count} item{kb.items_count === 1 ? '' : 's'}
                {kb.updated_at && ` · updated ${shortDate(kb.updated_at)}`}
                {' · '}
                {kb.is_memory ? 'Agent memory · read-only' : accessLabel(kb.access)}
            </p>
        </Link>
    );
}

function CreateForm({ isOwner, onDone }: { isOwner: boolean; onDone: () => void }) {
    const form = useForm({ name: '', description: '', instructions: '', allow_quoting: false });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/knowledge', { onSuccess: onDone });
            }}
            className="flex flex-col gap-3 rounded-xl border border-line bg-white p-5 dark:bg-card"
            aria-label="New knowledge base"
        >
            <div className="flex flex-col gap-1">
                <FieldLabel htmlFor="kb-name">Name</FieldLabel>
                <input id="kb-name" autoFocus value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className={fieldCls} />
                <FieldError message={form.errors.name} />
            </div>
            <div className="flex flex-col gap-1">
                <FieldLabel htmlFor="kb-desc">Description</FieldLabel>
                <input id="kb-desc" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} className={fieldCls} />
                <FieldError message={form.errors.description} />
            </div>
            <div className="flex flex-col gap-1">
                <FieldLabel htmlFor="kb-instr">Instructions for agents (optional)</FieldLabel>
                <textarea
                    id="kb-instr"
                    rows={3}
                    value={form.data.instructions}
                    onChange={(e) => form.setData('instructions', e.target.value)}
                    className={fieldCls}
                    placeholder="How should agents use and write to this knowledge base?"
                />
            </div>
            {isOwner && (
                <label className="flex items-center gap-2.5 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.allow_quoting}
                        onChange={(e) => form.setData('allow_quoting', e.target.checked)}
                        className="size-[18px] accent-brand"
                    />
                    Granted agents may quote this KB in channels
                </label>
            )}
            <div className="flex gap-2">
                <PrimaryButton type="submit" disabled={form.processing || !form.data.name.trim()}>
                    Create
                </PrimaryButton>
                <SecondaryButton onClick={onDone}>Cancel</SecondaryButton>
            </div>
            <p className="text-xs text-ink-3">You get read + write access. Grant others access from the Access tab.</p>
        </form>
    );
}
