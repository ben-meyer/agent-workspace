import { useEcho } from '@laravel/echo-react';
import { useEffect, useRef } from 'react';
import type { RunInfo, ThreadMessage } from '@/components/thread/types';

export type DeltaEvent = { channelId: number; runId: number; threadId: number | null; delta: string };
export type RunEvent = { run: RunInfo; step: { id: number; label: string; status: string } | null };

export type ChannelLiveHandlers = {
    onPosted?: (m: ThreadMessage) => void;
    onUpdated?: (m: ThreadMessage) => void;
    onDelta?: (e: DeltaEvent) => void;
    onRun?: (e: RunEvent) => void;
};

/** Subscribe to the private `channel.{id}` Reverb channel (message, delta and run events). */
export function useChannelLive(channelId: number, handlers: ChannelLiveHandlers): void {
    const ref = useRef(handlers);
    useEffect(() => {
        ref.current = handlers;
    });
    const name = `channel.${channelId}`;

    useEcho<{ message: ThreadMessage }>(name, '.message.posted', (e) => ref.current.onPosted?.(e.message), [name]);
    useEcho<{ message: ThreadMessage }>(name, '.message.updated', (e) => ref.current.onUpdated?.(e.message), [name]);
    useEcho<DeltaEvent>(name, '.message.delta', (e) => ref.current.onDelta?.(e), [name]);
    useEcho<RunEvent>(name, '.run.updated', (e) => ref.current.onRun?.(e), [name]);
}
