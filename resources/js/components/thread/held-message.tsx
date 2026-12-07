import { ShieldAlert } from 'lucide-react';
import type { ThreadMessage } from './types';

/**
 * Placeholder for a post that is held back (for example KB content that people in this channel may not see).
 * The Knowledge slice may replace this component with the full warning UI.
 */
export function HeldMessage({ message }: { message: ThreadMessage }) {
    const held = (message.meta?.held ?? {}) as { reason?: string };
    const who = message.held_for ?? 'the invoker';

    return (
        <div className="flex max-w-[680px] flex-col gap-1 rounded-[10px] border border-dashed border-line-strong bg-white/60 px-3.5 py-2.5 text-[13px] text-ink-3 dark:bg-transparent">
            <span className="flex items-center gap-2 font-medium text-ink-2">
                <ShieldAlert className="size-4 text-attention" aria-hidden />
                Held — waiting for {who}
            </span>
            {held.reason && <span>{held.reason}</span>}
        </div>
    );
}
