import { Head, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { AttachControl, AttachedList, ReviewLink, ScriptBadge, SkillStatus, shortHash } from '@/components/knowledge/skill-bits';
import type { SkillAgent, SkillVersionRow } from '@/components/knowledge/skill-bits';
import { FieldError, FieldLabel, PrimaryButton, SecondaryButton, fieldCls, shortDate } from '@/components/knowledge/ui';
import { PageHeader } from '@/components/workspace/page-header';

type Skill = { id: number; slug: string; name: string; description: string | null; versions: SkillVersionRow[] };
type Props = { skills: Skill[]; agents: SkillAgent[]; limits: { max_files: number; max_file_kb: number } };

export default function SkillsIndex({ skills, agents, limits }: Props) {
    const [adding, setAdding] = useState(false);

    return (
        <>
            <Head title="Skills" />
            <PageHeader
                title="Skills"
                subtitle="Packages for external agents. Review every version before it's used"
                actions={
                    <PrimaryButton onClick={() => setAdding((v) => !v)}>
                        <Plus className="size-4" /> Add skill
                    </PrimaryButton>
                }
            />
            <div className="flex max-w-5xl flex-col gap-5 px-4 py-5 sm:px-7">
                <p className="text-sm text-ink-3">
                    Skills are for external agents only. Native agents don't use skills. A new version is never used until you've read and approved it.
                </p>
                {adding && <AddSkill limits={limits} onDone={() => setAdding(false)} />}
                {skills.length === 0 && !adding && (
                    <div className="rounded-xl border border-dashed border-line-strong p-8 text-center text-sm text-ink-3">
                        No skills yet. Add one by uploading a SKILL.md or pasting it.
                    </div>
                )}
                {skills.map((s) => (
                    <section key={s.id} aria-label={s.name} className="flex flex-col gap-3 rounded-xl border border-line bg-white p-5 dark:bg-card">
                        <div className="flex flex-col gap-0.5">
                            <h2 className="font-display text-base font-semibold">{s.name}</h2>
                            {s.description && <p className="text-sm text-ink-3">{s.description}</p>}
                        </div>
                        <ul className="flex flex-col divide-y divide-line">
                            {s.versions.map((v) => (
                                <li key={v.id} className="flex flex-col gap-2 py-3 first:pt-0 last:pb-0">
                                    <div className="flex flex-wrap items-center gap-2.5">
                                        <span className="text-sm font-semibold">v{v.version}</span>
                                        <SkillStatus status={v.status} />
                                        {v.has_scripts && <ScriptBadge />}
                                        <span className="text-xs text-ink-3">
                                            {v.files_count} file{v.files_count === 1 ? '' : 's'} · {shortDate(v.created_at)}
                                        </span>
                                        <code className="text-xs text-ink-4" title={v.hash}>
                                            sha256 {shortHash(v.hash)}
                                        </code>
                                        <span className="flex-1" />
                                        <ReviewLink skillId={s.id} versionId={v.id}>
                                            {v.status === 'pending' ? 'Review' : 'View'}
                                        </ReviewLink>
                                    </div>
                                    {v.status === 'approved' && (
                                        <div className="flex flex-col gap-2 pl-0.5">
                                            <AttachedList version={v} agents={agents} />
                                            <AttachControl versionId={v.id} agents={agents} attachedIds={v.attached.map((a) => a.id)} />
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    </section>
                ))}
            </div>
        </>
    );
}

function AddSkill({ limits, onDone }: { limits: Props['limits']; onDone: () => void }) {
    const form = useForm<{ skill_md: string; files: File[]; paths: string[] }>({ skill_md: '', files: [], paths: [] });
    const pick = useRef<HTMLInputElement>(null);
    const errors = form.errors as Record<string, string>;
    const fileErr = Object.entries(errors).find(([k]) => k.startsWith('files'))?.[1];

    return (
        <form
            className="flex flex-col gap-3.5 rounded-xl border border-line bg-white p-5 dark:bg-card"
            onSubmit={(e) => {
                e.preventDefault();
                form.post('/skills', { forceFormData: true, onSuccess: onDone });
            }}
        >
            <h2 className="font-display text-base font-semibold">Add a skill</h2>
            <FieldLabel htmlFor="skill-md">SKILL.md (paste it, or upload it below)</FieldLabel>
            <textarea
                id="skill-md"
                rows={9}
                value={form.data.skill_md}
                onChange={(e) => form.setData('skill_md', e.target.value)}
                placeholder={'---\nname: my-skill\ndescription: What it does\nversion: 1.0\n---\n\nInstructions…'}
                className={fieldCls + ' font-mono text-[13px]'}
            />
            <FieldError message={errors.skill_md} />
            <div className="flex flex-wrap items-center gap-2.5">
                <input
                    ref={pick}
                    type="file"
                    multiple
                    className="sr-only"
                    aria-label="Skill files"
                    onChange={(e) => {
                        const files = Array.from(e.target.files ?? []);
                        form.setData((d) => ({
                            ...d,
                            files,
                            paths: files.map((f) => (f as File & { webkitRelativePath?: string }).webkitRelativePath || f.name),
                        }));
                    }}
                />
                <SecondaryButton onClick={() => pick.current?.click()}>Choose files (SKILL.md and others)</SecondaryButton>
                <span className="text-xs text-ink-3">
                    {form.data.files.length > 0
                        ? form.data.files.map((f) => f.name).join(', ')
                        : `Text files only. Up to ${limits.max_files} files, ${limits.max_file_kb} KB each.`}
                </span>
            </div>
            <FieldError message={fileErr} />
            <div className="flex gap-2.5">
                <PrimaryButton type="submit" disabled={form.processing || (!form.data.skill_md.trim() && form.data.files.length === 0)}>
                    Add for review
                </PrimaryButton>
                <SecondaryButton onClick={onDone}>Cancel</SecondaryButton>
            </div>
            <p className="text-xs text-ink-3">The new version waits for your approval. Nothing runs until you've read it.</p>
        </form>
    );
}
