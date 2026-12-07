import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/** White card with a Space Grotesk heading, as in the Connection design. */
export function Section({
    id,
    title,
    description,
    children,
    className,
    action,
}: {
    id?: string;
    title: ReactNode;
    description?: ReactNode;
    children: ReactNode;
    className?: string;
    action?: ReactNode;
}) {
    return (
        <section
            aria-labelledby={id}
            className={cn(
                'flex flex-col gap-4 rounded-xl border border-line bg-white p-[22px] dark:bg-card',
                className,
            )}
        >
            <div className="flex items-start gap-3">
                <div className="flex flex-1 flex-col gap-1">
                    <h2 id={id} className="font-display text-base font-semibold">
                        {title}
                    </h2>
                    {description && (
                        <span className="text-[13px] text-ink-3">{description}</span>
                    )}
                </div>
                {action}
            </div>
            {children}
        </section>
    );
}

export const inputCls =
    'h-10 w-full rounded-lg border border-line-strong bg-white px-3 text-sm text-ink outline-none placeholder:text-ink-4 focus-visible:border-brand focus-visible:ring-[3px] focus-visible:ring-brand/20 dark:bg-card';

export function Field({
    label,
    hint,
    error,
    children,
    className,
}: {
    label: string;
    hint?: ReactNode;
    error?: string;
    children: ReactNode;
    className?: string;
}) {
    return (
        <label className={cn('flex flex-col gap-1.5 text-sm', className)}>
            <span className="font-medium text-ink-2">{label}</span>
            {children}
            {hint && <span className="text-xs text-ink-3">{hint}</span>}
            {error && <span className="text-xs text-danger">{error}</span>}
        </label>
    );
}

export function Pill({
    children,
    tone = 'neutral',
}: {
    children: ReactNode;
    tone?: 'neutral' | 'brand' | 'attention' | 'danger' | 'success';
}) {
    const tones = {
        neutral: 'bg-[#EDEFF3] text-ink-2 dark:bg-hover',
        brand: 'bg-brand-soft text-brand-hover',
        attention: 'bg-attention-soft text-attention-ink',
        danger: 'bg-danger-soft text-danger',
        success: 'bg-success-soft text-success',
    } as const;

    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-semibold',
                tones[tone],
            )}
        >
            {children}
        </span>
    );
}

export function agentKind(a: {
    type: string;
    scope: string;
    principal_name: string | null;
}): string {
    if (a.scope === 'personal') {
        return `Personal · on behalf of ${a.principal_name ?? 'someone'}`;
    }

    return a.type === 'native' ? 'Native agent' : 'External agent';
}

export function CodeBlock({ children }: { children: string }) {
    return (
        <pre className="m-0 rounded-[10px] bg-[#0F1115] px-4 py-3.5 font-mono text-[13px] leading-[1.6] break-all whitespace-pre-wrap text-[#EDEFF3]">
            {children}
        </pre>
    );
}
