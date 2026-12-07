import { ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import { formatDuration } from '@/components/workspace/agent-status';
import { cn } from '@/lib/utils';
import { jsonRequest } from './api';
import type { RunInfo } from './types';
import { isActive } from './types';

type Step = { id: number; kind: string; label: string; status: string };

function useElapsed(run: RunInfo): number {
    const active = isActive(run);
    const [now, setNow] = useState(() => Date.now());
    useEffect(() => {
        if (!active) {
            return;
        }
        const t = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(t);
    }, [active]);
    if (active && run.started_at) {
        return Math.max(0, Math.round((now - new Date(run.started_at).getTime()) / 1000));
    }

    return run.duration_seconds;
}

export function runLabel(run: RunInfo, seconds: number): string {
    const steps = `${run.steps_count} ${run.steps_count === 1 ? 'step' : 'steps'}`;
    const d = formatDuration(seconds);
    switch (run.status) {
        case 'queued':
            return 'Queued';
        case 'running':
        case 'waiting_approval':
            return `Working for ${d} · ${steps}`;
        case 'failed':
            return `Failed after ${d} · ${steps}`;
        case 'stopped':
            return `Stopped after ${d} · ${steps}`;
        case 'breached':
            return `Stopped at a limit after ${d} · ${steps}`;
        default:
            return `Worked for ${d} · ${steps}`;
    }
}

/** One folded line per run ("Worked for 2m · 6 steps"), expandable to the steps the agent reported. */
export function RunLine({ run }: { run: RunInfo }) {
    const [open, setOpen] = useState(false);
    const [steps, setSteps] = useState<Step[] | null>(null);
    const [error, setError] = useState<string | null>(null);
    const seconds = useElapsed(run);

    useEffect(() => {
        if (!open) {
            return;
        }
        let cancelled = false;
        void jsonRequest<{ steps: Step[] }>('GET', `/runs/${run.id}/steps`).then((r) => {
            if (cancelled) {
                return;
            }
            if (r.ok) {
                setSteps(r.data.steps);
                setError(null);
            } else {
                setError(r.error);
            }
        });

        return () => {
            cancelled = true;
        };
    }, [open, run.id, run.steps_count, run.status]);

    return (
        <div className="flex flex-col gap-2">
            <button
                type="button"
                aria-expanded={open}
                onClick={() => setOpen((v) => !v)}
                className="inline-flex min-h-8 items-center gap-2 self-start rounded-lg border border-line-strong bg-white px-3 text-[13px] font-medium text-ink-3 hover:bg-hover dark:bg-card"
            >
                <ChevronRight
                    className={cn('size-3.5 transition-transform', open && 'rotate-90')}
                    aria-hidden
                />
                {runLabel(run, seconds)}
            </button>
            {open && (
                <div className="rounded-[10px] border border-line bg-white px-4 py-3 text-[13px] text-ink-2 dark:bg-card">
                    {error && <p className="text-danger">{error}</p>}
                    {!error && steps === null && <p className="text-ink-3">Loading steps…</p>}
                    {steps && steps.length === 0 && (
                        <p className="text-ink-3">No steps reported yet.</p>
                    )}
                    {steps && steps.length > 0 && (
                        <ol className="list-decimal space-y-1 pl-5 leading-relaxed">
                            {steps.map((s) => (
                                <li
                                    key={s.id}
                                    className={cn(s.status === 'failed' && 'text-danger')}
                                >
                                    {s.label}
                                </li>
                            ))}
                        </ol>
                    )}
                    {run.error && <p className="mt-2 text-danger">{run.error}</p>}
                </div>
            )}
        </div>
    );
}
