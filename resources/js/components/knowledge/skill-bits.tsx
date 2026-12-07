import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { SecondaryButton, fieldCls } from '@/components/knowledge/ui';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';
import type { MemberCard } from '@/types';

export type SkillVersionRow = {
    id: number;
    skill_id: number;
    version: string;
    hash: string;
    status: 'pending' | 'approved' | 'rejected';
    has_scripts: boolean;
    files_count: number;
    approved_at: string | null;
    created_at: string | null;
    attached: { id: number; name: string }[];
};

export type SkillAgent = { id: number; member: MemberCard; pinned_version_id?: number | null };

const styles: Record<string, string> = {
    pending: 'bg-attention-soft text-attention-ink dark:text-attention',
    approved: 'bg-success-soft text-success',
    rejected: 'bg-danger-soft text-danger',
};

export function SkillStatus({ status }: { status: string }) {
    return (
        <span className={cn('inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium capitalize', styles[status] ?? styles.pending)}>
            {status === 'pending' ? 'Needs review' : status}
        </span>
    );
}

export function ScriptBadge() {
    return <span className="inline-flex items-center rounded-md bg-attention-soft px-2 py-0.5 text-xs font-medium text-attention-ink dark:text-attention">Contains scripts</span>;
}

export const shortHash = (h: string) => `${h.slice(0, 12)}…`;

/** Attach an approved version to an external agent (one pinned version per skill per agent). */
export function AttachControl({ versionId, agents, attachedIds }: { versionId: number; agents: SkillAgent[]; attachedIds: number[] }) {
    const [agentId, setAgentId] = useState('');
    const [error, setError] = useState<string | null>(null);
    const options = agents.filter((a) => !attachedIds.includes(a.id));

    return (
        <div className="flex flex-col gap-1">
            <div className="flex flex-wrap items-center gap-2">
                <select
                    aria-label="Agent to attach"
                    value={agentId}
                    onChange={(e) => setAgentId(e.target.value)}
                    className={cn(fieldCls, 'w-auto min-w-44 py-2')}
                >
                    <option value="">Choose an external agent…</option>
                    {options.map((a) => (
                        <option key={a.id} value={a.id}>
                            {a.member.name}
                        </option>
                    ))}
                </select>
                <SecondaryButton
                    disabled={!agentId}
                    className="min-h-9 text-[13px]"
                    onClick={() => {
                        setError(null);
                        router.post(
                            `/skills/versions/${versionId}/attach`,
                            { agent_id: Number(agentId) },
                            {
                                preserveScroll: true,
                                onSuccess: () => setAgentId(''),
                                onError: (e) => setError(e.agent_id ?? Object.values(e)[0] ?? 'Could not attach.'),
                            },
                        );
                    }}
                >
                    Attach
                </SecondaryButton>
            </div>
            {error && (
                <p role="alert" className="text-xs text-danger">
                    {error}
                </p>
            )}
            {agents.length === 0 && <p className="text-xs text-ink-3">No external agents yet. Native agents don't use skills.</p>}
        </div>
    );
}

export function AttachedList({ version, agents }: { version: { id: number; attached: { id: number; name: string }[] }; agents: SkillAgent[] }) {
    if (version.attached.length === 0) {
        return <span className="text-xs text-ink-3">Not attached to any agent</span>;
    }

    return (
        <ul className="flex flex-wrap gap-2">
            {version.attached.map((a) => {
                const agent = agents.find((x) => x.id === a.id);

                return (
                    <li key={a.id} className="inline-flex items-center gap-1.5 rounded-lg border border-line bg-white py-1 pr-1 pl-1.5 text-[13px] dark:bg-card">
                        {agent && <MemberAvatar member={agent.member} size="xs" />}
                        {a.name}
                        <button
                            type="button"
                            aria-label={`Detach from ${a.name}`}
                            className="rounded-md px-1.5 text-ink-3 hover:bg-hover hover:text-danger"
                            onClick={() => router.delete(`/skills/versions/${version.id}/agents/${a.id}`, { preserveScroll: true })}
                        >
                            ×
                        </button>
                    </li>
                );
            })}
        </ul>
    );
}

export function ReviewLink({ skillId, versionId, children }: { skillId: number; versionId: number; children: React.ReactNode }) {
    return (
        <Link href={`/skills/${skillId}/versions/${versionId}`} className="text-sm text-brand hover:text-brand-hover">
            {children}
        </Link>
    );
}
