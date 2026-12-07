import { cn } from '@/lib/utils';

/** Labelled usage bar (budgets, loop limits). Turns amber at 80%, red at 100%. */
export function Meter({
    label,
    value,
    max,
    format = (v) => String(v),
    className,
}: {
    label: string;
    value: number;
    max: number;
    format?: (v: number) => string;
    className?: string;
}) {
    const ratio = max > 0 ? Math.min(1, value / max) : value > 0 ? 1 : 0;
    const tone =
        ratio >= 1 ? 'bg-danger' : ratio >= 0.8 ? 'bg-attention' : 'bg-brand';

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <div className="flex justify-between text-xs text-ink-3">
                <span>{label}</span>
                <span className="font-medium text-ink-2 tabular-nums">
                    {format(value)} / {max > 0 ? format(max) : '0'}
                </span>
            </div>
            <div
                className="h-1.5 overflow-hidden rounded-full bg-[#EDEFF3] dark:bg-hover"
                role="meter"
                aria-valuenow={value}
                aria-valuemin={0}
                aria-valuemax={max}
                aria-label={label}
            >
                <div
                    className={cn('h-full rounded-full transition-all', tone)}
                    style={{ width: `${ratio * 100}%` }}
                />
            </div>
        </div>
    );
}
