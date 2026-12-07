import { FileText, MessageSquare, StickyNote } from 'lucide-react';
import type { ButtonHTMLAttributes, ReactNode } from 'react';
import { cn } from '@/lib/utils';
import type { KbItemRow } from './types';

const base =
    'inline-flex min-h-10 items-center justify-center gap-2 rounded-lg px-4 text-sm whitespace-nowrap transition-colors disabled:pointer-events-none disabled:opacity-50';

export function PrimaryButton({ className, ...props }: ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            {...props}
            className={cn(
                base,
                'bg-brand font-semibold text-white shadow-[inset_0_1px_0_rgba(255,255,255,.22),0_6px_18px_-6px_rgba(43,89,255,.65)] hover:bg-brand-hover',
                className,
            )}
        />
    );
}

export function SecondaryButton({ className, ...props }: ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            {...props}
            className={cn(
                base,
                'border border-line-strong bg-white font-medium text-ink hover:bg-hover dark:bg-card',
                className,
            )}
        />
    );
}

export function DangerButton({ className, ...props }: ButtonHTMLAttributes<HTMLButtonElement>) {
    return (
        <button
            type="button"
            {...props}
            className={cn(
                base,
                'border border-danger/30 bg-white font-medium text-danger hover:bg-danger-soft dark:bg-card',
                className,
            )}
        />
    );
}

export const fieldCls =
    'w-full rounded-lg border border-line-strong bg-white px-3 py-2.5 text-sm text-ink outline-none placeholder:text-ink-4 focus-visible:border-brand focus-visible:ring-[3px] focus-visible:ring-brand/20 dark:bg-card';

export function FieldLabel({ htmlFor, children }: { htmlFor?: string; children: ReactNode }) {
    return (
        <label htmlFor={htmlFor} className="text-xs text-ink-3">
            {children}
        </label>
    );
}

export function FieldError({ message }: { message?: string }) {
    return message ? (
        <p role="alert" className="text-xs text-danger">
            {message}
        </p>
    ) : null;
}

export const kindLabel: Record<string, string> = {
    note: 'Note',
    file: 'File',
    thread: 'Saved thread',
    doc: 'Doc',
};

export function KindIcon({ kind, className }: { kind: string; className?: string }) {
    const Icon = kind === 'thread' ? MessageSquare : kind === 'note' ? StickyNote : FileText;

    return <Icon className={cn('size-4 text-ink-3', className)} aria-hidden />;
}

const statusStyles: Record<string, string> = {
    indexed: 'bg-success-soft text-success',
    pending: 'bg-attention-soft text-attention',
    indexing: 'bg-attention-soft text-attention',
    failed: 'bg-danger-soft text-danger',
    not_searchable: 'bg-hover text-ink-3',
};

const statusLabels: Record<string, string> = {
    indexed: 'Indexed',
    pending: 'Queued',
    indexing: 'Indexing',
    failed: 'Index failed',
    not_searchable: 'Not searchable',
};

export function IndexStatus({ status }: { status: KbItemRow['index_status'] }) {
    return (
        <span
            className={cn(
                'inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium',
                statusStyles[status] ?? statusStyles.pending,
            )}
        >
            {statusLabels[status] ?? status}
        </span>
    );
}

/** "Today", "Yesterday", "2 Dec" (with year when it is another year). */
export function shortDate(iso: string | null): string {
    if (!iso) {
        return '';
    }
    const d = new Date(iso);
    const now = new Date();
    const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime();
    const diff = Math.round((day(now) - day(d)) / 86_400_000);
    if (diff === 0) {
        return 'Today';
    }
    if (diff === 1) {
        return 'Yesterday';
    }

    return d.toLocaleDateString('en-GB', {
        day: 'numeric',
        month: 'short',
        ...(d.getFullYear() !== now.getFullYear() ? { year: 'numeric' } : {}),
    });
}

export function formatBytes(n: number): string {
    if (n < 1024) {
        return `${n} B`;
    }
    if (n < 1024 * 1024) {
        return `${(n / 1024).toFixed(1)} KB`;
    }

    return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

export const accessLabel = (a: string | null) => (a === 'write' ? 'Read + write' : a === 'read' ? 'Read' : 'No access');
