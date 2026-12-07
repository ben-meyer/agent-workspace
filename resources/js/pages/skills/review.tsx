import { Head, Link, router } from '@inertiajs/react';
import { AlertTriangle } from 'lucide-react';
import { AttachControl, AttachedList, ScriptBadge, SkillStatus } from '@/components/knowledge/skill-bits';
import type { SkillAgent, SkillVersionRow } from '@/components/knowledge/skill-bits';
import { DangerButton, PrimaryButton, shortDate } from '@/components/knowledge/ui';
import { PageHeader } from '@/components/workspace/page-header';
import { cn } from '@/lib/utils';

type Props = {
    skill: { id: number; slug: string; name: string; description: string | null };
    version: SkillVersionRow & {
        skill_md: string;
        files: { path: string; content: string; is_script: boolean }[];
        approved_by: string | null;
        hash_ok: boolean;
    };
    siblings: { id: number; version: string; status: string }[];
    agents: SkillAgent[];
};

export default function SkillReview({ skill, version, siblings, agents }: Props) {
    const base = `/skills/${skill.id}/versions/${version.id}`;
    const scripts = version.files.filter((f) => f.is_script);

    return (
        <>
            <Head title={`${skill.name} v${version.version}`} />
            <PageHeader
                title={skill.name}
                subtitle={`Version ${version.version}`}
                actions={
                    <Link href="/skills" className="text-sm text-brand hover:text-brand-hover">
                        ← All skills
                    </Link>
                }
            />
            <div className="flex max-w-4xl flex-col gap-5 px-4 py-5 sm:px-7">
                <div className="flex flex-wrap items-center gap-2.5">
                    <SkillStatus status={version.status} />
                    {version.has_scripts && <ScriptBadge />}
                    <span className="text-sm text-ink-3">
                        Added {shortDate(version.created_at)}
                        {version.approved_at && ` · approved ${shortDate(version.approved_at)}${version.approved_by ? ` by ${version.approved_by}` : ''}`}
                    </span>
                </div>

                {siblings.length > 1 && (
                    <nav aria-label="Other versions" className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="text-ink-3">Versions:</span>
                        {siblings.map((s) => (
                            <Link
                                key={s.id}
                                href={`/skills/${skill.id}/versions/${s.id}`}
                                className={cn('rounded-md px-2 py-0.5', s.id === version.id ? 'bg-brand-soft font-semibold text-brand-hover' : 'text-brand hover:bg-hover')}
                            >
                                v{s.version} · {s.status}
                            </Link>
                        ))}
                    </nav>
                )}

                {(version.has_scripts || scripts.length > 0) && (
                    <div role="alert" className="flex gap-2.5 rounded-xl border border-attention/40 bg-attention-soft p-4 text-sm text-attention-ink dark:text-attention">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <div>
                            <strong>This skill contains scripts.</strong> An external agent may run them with its own access. Read every line below before approving.
                            {scripts.length > 0 && <span className="mt-1 block text-[13px]">Scripts: {scripts.map((f) => f.path).join(', ')}</span>}
                        </div>
                    </div>
                )}

                <section className="flex flex-col gap-1.5 rounded-xl border border-line bg-white p-4 dark:bg-card">
                    <h2 className="text-xs font-semibold tracking-wide text-ink-3 uppercase">Pinned hash (sha256)</h2>
                    <code className="text-[13px] break-all text-ink">{version.hash}</code>
                    <p className={cn('text-xs', version.hash_ok ? 'text-success' : 'text-danger')}>
                        {version.hash_ok ? 'Matches the content shown here. Approving pins exactly this content.' : 'The stored content no longer matches this hash. Do not approve.'}
                    </p>
                </section>

                <section aria-label="SKILL.md" className="flex flex-col gap-2">
                    <h2 className="font-display text-sm font-semibold">SKILL.md</h2>
                    <pre className="max-h-[520px] overflow-auto rounded-lg border border-line bg-white p-4 font-mono text-[13px] leading-relaxed whitespace-pre-wrap dark:bg-card">
                        {version.skill_md}
                    </pre>
                </section>

                <section aria-label="Files" className="flex flex-col gap-3">
                    <h2 className="font-display text-sm font-semibold">
                        Files · {version.files.length}
                    </h2>
                    {version.files.length === 0 && <p className="text-sm text-ink-3">No other files.</p>}
                    {version.files.map((f) => (
                        <div
                            key={f.path}
                            className={cn('overflow-hidden rounded-lg border', f.is_script ? 'border-attention/50' : 'border-line')}
                        >
                            <div className={cn('flex items-center gap-2 px-3 py-2 text-[13px]', f.is_script ? 'bg-attention-soft text-attention-ink dark:text-attention' : 'bg-hover text-ink-2')}>
                                {f.is_script && <AlertTriangle className="size-4" aria-hidden />}
                                <code className="font-semibold">{f.path}</code>
                                {f.is_script && <span className="ml-auto font-medium">Script. Can run code</span>}
                            </div>
                            <pre className="max-h-[420px] overflow-auto bg-white p-3.5 font-mono text-[13px] leading-relaxed whitespace-pre-wrap dark:bg-card">{f.content}</pre>
                        </div>
                    ))}
                </section>

                {version.status === 'pending' && (
                    <div className="flex flex-wrap gap-2.5">
                        <PrimaryButton disabled={!version.hash_ok} onClick={() => router.post(`${base}/approve`, {}, { preserveScroll: true })}>
                            Approve this version
                        </PrimaryButton>
                        <DangerButton onClick={() => router.post(`${base}/reject`)}>Reject</DangerButton>
                    </div>
                )}
                {version.status === 'approved' && (
                    <div className="flex flex-col gap-3">
                        <div className="flex">
                            <DangerButton
                                onClick={() => {
                                    if (confirm('Reject this version? It will be detached from every agent.')) {
                                        router.post(`${base}/reject`);
                                    }
                                }}
                            >
                                Reject
                            </DangerButton>
                        </div>
                        <section aria-label="Agents" className="flex flex-col gap-2.5 rounded-xl border border-line bg-white p-4 dark:bg-card">
                            <h2 className="font-display text-sm font-semibold">Attached to</h2>
                            <AttachedList version={version} agents={agents} />
                            <AttachControl versionId={version.id} agents={agents} attachedIds={version.attached.map((a) => a.id)} />
                            <p className="text-xs text-ink-3">An agent uses one version of a skill at a time. Attaching this version replaces any other.</p>
                        </section>
                    </div>
                )}
                {version.status === 'rejected' && <p className="text-sm text-ink-3">This version was rejected and can't be attached.</p>}
            </div>
        </>
    );
}
