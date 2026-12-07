import { Bell, BellOff } from 'lucide-react';
import { useEffect, useState } from 'react';
import { jsonRequest } from '@/components/thread/api';

function toKey(base64: string): Uint8Array {
    const pad = '='.repeat((4 - (base64.length % 4)) % 4);
    const raw = atob((base64 + pad).replace(/-/g, '+').replace(/_/g, '/'));

    return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

type State = 'loading' | 'unsupported' | 'unconfigured' | 'denied' | 'off' | 'on';

/**
 * "Enable notifications": subscribes this device to content-free Web Push (the "Needs you" inbox is the
 * only source of notifications).
 */
export function PushToggle() {
    const [state, setState] = useState<State>('loading');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        void (async () => {
            if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
                return setState('unsupported');
            }
            const key = await jsonRequest<{ public_key: string | null }>('GET', '/push-subscriptions/key');
            if (!key.ok || !key.data.public_key) {
                return setState('unconfigured');
            }
            if (Notification.permission === 'denied') {
                return setState('denied');
            }
            const reg = await navigator.serviceWorker.getRegistration();
            const sub = await reg?.pushManager.getSubscription();
            setState(sub ? 'on' : 'off');
        })();
    }, []);

    const enable = async () => {
        setBusy(true);
        setError(null);
        try {
            const key = await jsonRequest<{ public_key: string | null }>('GET', '/push-subscriptions/key');
            if (!key.ok || !key.data.public_key) {
                throw new Error('Push is not configured on this server.');
            }
            if ((await Notification.requestPermission()) !== 'granted') {
                setState('denied');

                return;
            }
            const reg = await navigator.serviceWorker.ready;
            const sub = await reg.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: toKey(key.data.public_key) as BufferSource,
            });
            const res = await jsonRequest('POST', '/push-subscriptions', sub.toJSON());
            if (!res.ok) {
                throw new Error(res.error);
            }
            setState('on');
        } catch (e) {
            setError(e instanceof Error ? e.message : 'Could not enable notifications.');
        } finally {
            setBusy(false);
        }
    };

    const disable = async () => {
        setBusy(true);
        try {
            const reg = await navigator.serviceWorker.getRegistration();
            const sub = await reg?.pushManager.getSubscription();
            if (sub) {
                await jsonRequest('DELETE', '/push-subscriptions', { endpoint: sub.endpoint });
                await sub.unsubscribe();
            }
            setState('off');
        } finally {
            setBusy(false);
        }
    };

    const hint: Partial<Record<State, string>> = {
        unsupported: 'This browser does not support push notifications. Install the app to your home screen on iOS.',
        unconfigured: 'Push is not configured on this server yet (run `php artisan workspace:vapid`).',
        denied: 'Notifications are blocked in your browser settings.',
    };

    return (
        <div className="flex flex-col gap-2 rounded-xl border border-line bg-white p-4 dark:bg-card">
            <div className="flex items-center gap-3">
                {state === 'on' ? <Bell className="size-5 text-brand" aria-hidden /> : <BellOff className="size-5 text-ink-3" aria-hidden />}
                <div className="flex min-w-0 flex-1 flex-col">
                    <span className="text-sm font-semibold">Push notifications</span>
                    <span className="text-xs text-ink-3">
                        Only your &ldquo;Needs you&rdquo; inbox notifies you. Notifications carry a title, never content.
                    </span>
                </div>
                {(state === 'off' || state === 'on') && (
                    <button
                        type="button"
                        disabled={busy}
                        onClick={state === 'on' ? disable : enable}
                        className="min-h-9 rounded-lg border border-line-strong px-3.5 text-[13px] font-medium hover:bg-hover disabled:opacity-60"
                    >
                        {state === 'on' ? 'Turn off' : 'Enable notifications'}
                    </button>
                )}
            </div>
            {hint[state] && <p className="m-0 text-xs text-ink-3">{hint[state]}</p>}
            {error && <p role="alert" className="m-0 text-xs text-danger">{error}</p>}
        </div>
    );
}
