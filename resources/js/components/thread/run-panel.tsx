import { router } from '@inertiajs/react';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { Meter } from '@/components/workspace/meter';
import { formatClock } from '@/components/workspace/agent-status';
import type { FocusRun, RunInfo } from './types';
import { isActive } from './types';

/** "This run" aside: who, when, meters, loop guard and Stop. */
export function RunPanel({ focus, live }: { focus: FocusRun; live: RunInfo | undefined }) {
    const run = { ...focus, ...(live ?? {}) } as FocusRun;
    const active = isActive(run);

    return (
        <aside
            aria-label="This run"
            className="flex flex-col gap-[22px] border-line bg-[#FAFBFC] p-6 max-lg:border-t lg:w-[340px] lg:shrink-0 lg:border-l dark:bg-card"
        >
            <div className="flex items-center gap-3">
                <MemberAvatar member={run.agent} size="lg" />
                <div className="flex min-w-0 flex-col gap-0.5">
                    <h2 className="m-0 font-display text-base font-semibold">{run.agent.name}&apos;s run</h2>
                    <span className="text-[13px] text-ink-3">
                        {[run.role, run.manager_name && `reports to ${run.manager_name}`].filter(Boolean).join(' · ') || 'Agent'}
                    </span>
                </div>
            </div>

            <dl className="m-0 grid grid-cols-[auto_1fr] gap-x-4 gap-y-2.5 text-[13px]">
                <dt className="text-ink-3">Invoker</dt>
                <dd className="m-0">{run.invoker_name ?? '—'}</dd>
                <dt className="text-ink-3">Started</dt>
                <dd className="m-0">{run.started_at ? formatClock(run.started_at) : '—'}</dd>
                <dt className="text-ink-3">KBs used</dt>
                <dd className="m-0">{run.kbs_used.length ? run.kbs_used.join(', ') : '—'}</dd>
                <dt className="text-ink-3">Runs on</dt>
                <dd className="m-0">{run.runs_on}</dd>
                <dt className="text-ink-3">Status</dt>
                <dd className="m-0 capitalize">{run.status.replace('_', ' ')}</dd>
            </dl>

            <div className="flex flex-col gap-3.5">
                <Meter label="Workspace actions this run" value={run.actions_count} max={run.actions_limit} />
                <Meter label="Runs this month" value={run.budget.runs} max={run.budget.run_limit} />
            </div>

            <div className="flex flex-col gap-1.5 text-[13px] text-ink-2">
                <span className="font-semibold text-ink">Loop guard</span>
                <span>
                    Agent turns without a human: {run.loop.turns} of {run.loop.turns_limit}
                </span>
                <span>
                    Delegation depth: {run.loop.depth} of {run.loop.depth_limit}
                </span>
            </div>

            {active && run.can_stop && (
                <button
                    type="button"
                    onClick={() => {
                        if (window.confirm(`Stop ${run.agent.name}'s run?`)) {
                            router.post(`/runs/${run.id}/stop`, {}, { preserveScroll: true });
                        }
                    }}
                    className="mt-auto min-h-9 rounded-lg border border-[#E8CFC9] bg-white px-3.5 text-[13px] font-medium text-danger hover:bg-danger-soft dark:bg-transparent"
                >
                    Stop run
                </button>
            )}
        </aside>
    );
}
