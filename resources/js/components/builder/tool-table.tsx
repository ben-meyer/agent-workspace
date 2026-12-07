import { cn } from '@/lib/utils';
import type { BuilderProps, Policy } from './types';

const styles: Record<Policy, string> = {
    allow: 'bg-brand-soft text-brand-hover',
    ask: 'bg-attention-soft text-attention-ink',
    deny: 'bg-[#EDEFF3] text-ink-2 dark:bg-hover',
};

export function PolicyToggle({
    name,
    value,
    disabled,
    onChange,
}: {
    name: string;
    value: Policy;
    disabled?: boolean;
    onChange: (p: Policy) => void;
}) {
    return (
        <div
            role="radiogroup"
            aria-label={`Policy for ${name}`}
            className="inline-flex overflow-hidden rounded-lg border border-line-strong"
        >
            {(['allow', 'ask', 'deny'] as Policy[]).map((p) => (
                <button
                    key={p}
                    type="button"
                    role="radio"
                    aria-checked={value === p}
                    disabled={disabled && p !== 'deny'}
                    onClick={() => onChange(p)}
                    className={cn(
                        'min-h-8 min-w-14 px-2.5 text-xs font-semibold capitalize disabled:cursor-not-allowed disabled:opacity-40',
                        value === p ? styles[p] : 'bg-white text-ink-3 dark:bg-card',
                    )}
                >
                    {p}
                </button>
            ))}
        </div>
    );
}

export function ToolTable({
    server,
    policies,
    onChange,
}: {
    server: BuilderProps['options']['mcp_servers'][number];
    policies: Record<string, Policy>;
    onChange: (toolId: number, p: Policy) => void;
}) {
    const tools = server.tools;
    if (tools.length === 0) {
        return <p className="m-0 text-[13px] text-ink-3">No tools yet. Sync this server on the Tools page.</p>;
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full border-collapse text-sm">
                <thead>
                    <tr className="text-left text-xs font-semibold text-ink-3">
                        <th className="border-b border-line px-3 py-2">Tool</th>
                        <th className="border-b border-line px-3 py-2">Kind</th>
                        <th className="border-b border-line px-3 py-2">Policy</th>
                    </tr>
                </thead>
                <tbody>
                    {tools.map((t) => {
                        const needsReview = t.review_status !== 'reviewed';
                        const value: Policy = needsReview ? 'deny' : (policies[t.id] ?? t.suggested);

                        return (
                            <tr key={t.id} className={cn(needsReview && 'bg-attention-soft/40')}>
                                <td className="border-b border-line px-3 py-2.5 align-top">
                                    <span className="font-mono text-[13px]">{t.name}</span>
                                    {needsReview && (
                                        <span className="ml-2 rounded bg-attention-soft px-1.5 py-0.5 text-[11px] font-semibold text-attention-ink">
                                            {t.review_status === 'changed' ? 'Changed' : 'New'}, review
                                        </span>
                                    )}
                                    {t.description && (
                                        <div className="mt-0.5 max-w-md text-xs text-ink-3">{t.description}</div>
                                    )}
                                </td>
                                <td className="border-b border-line px-3 py-2.5 align-top text-ink-3">{t.kind}</td>
                                <td className="border-b border-line px-3 py-2.5 align-top">
                                    <PolicyToggle
                                        name={t.name}
                                        value={value}
                                        disabled={needsReview}
                                        onChange={(p) => onChange(t.id, p)}
                                    />
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}
