import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

export function PageHeader({
    title,
    subtitle,
    actions,
    className,
}: {
    title: ReactNode;
    subtitle?: ReactNode;
    actions?: ReactNode;
    className?: string;
}) {
    return (
        <header
            className={cn(
                'flex min-h-16 flex-wrap items-center gap-3 border-b border-line bg-white px-6 py-3 dark:bg-canvas',
                className,
            )}
        >
            {/* Stacked on phones so the title never truncates; side by side from sm up. */}
            <div className="flex min-w-0 flex-1 flex-col gap-0.5 sm:flex-row sm:items-baseline sm:gap-3">
                <h1 className="shrink-0 truncate font-display text-lg font-semibold text-ink">
                    {title}
                </h1>
                {subtitle && (
                    <span className="min-w-0 text-sm text-ink-3 sm:truncate">
                        {subtitle}
                    </span>
                )}
            </div>
            {actions && <div className="flex items-center gap-2">{actions}</div>}
        </header>
    );
}
