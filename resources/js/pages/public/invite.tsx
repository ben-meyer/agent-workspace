import { Head, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';

type Props = {
    state: 'ok' | 'invalid' | 'used' | 'revoked' | 'expired';
    workspace: string;
    invitation: { email: string; role: string; inviter: string | null; channels: string[]; expires_at: string } | null;
};

const messages: Record<string, string> = {
    invalid: 'This invitation link is not valid.',
    used: 'This invitation has already been used. Sign in instead.',
    revoked: 'This invitation was revoked.',
    expired: 'This invitation has expired. Ask for a new one.',
};

export default function Invite({ state, workspace, invitation }: Props) {
    const token = typeof window !== 'undefined' ? window.location.pathname.split('/').pop() : '';
    const form = useForm({ name: '', password: '', password_confirmation: '' });

    return (
        <div className="flex min-h-svh items-center justify-center bg-canvas px-4 py-10 text-ink">
            <Head title="Join the workspace" />
            <div className="flex w-full max-w-md flex-col gap-6 rounded-2xl border border-line bg-white p-7 shadow-sm dark:bg-card">
                <div className="flex items-center gap-2.5">
                    <div className="flex size-8 items-center justify-center rounded-lg bg-brand font-display text-sm font-semibold text-white shadow-[0_0_0_3px_rgba(43,89,255,.15)]">W</div>
                    <span className="font-display text-base font-semibold">{workspace}</span>
                </div>

                {state !== 'ok' || !invitation ? (
                    <div className="flex flex-col gap-3">
                        <h1 className="m-0 font-display text-xl font-semibold">Invitation unavailable</h1>
                        <p className="m-0 text-sm text-ink-3">{messages[state]}</p>
                        <a href="/login" className="text-sm font-medium text-brand hover:text-brand-hover">Go to sign in</a>
                    </div>
                ) : (
                    <>
                        <div className="flex flex-col gap-1.5">
                            <h1 className="m-0 font-display text-xl font-semibold">
                                {invitation.inviter ? `${invitation.inviter} invited you` : 'You are invited'}
                            </h1>
                            <p className="m-0 text-sm text-ink-3">
                                Join {workspace} as a {invitation.role}
                                {invitation.channels.length > 0 && <> in {invitation.channels.map((c) => `#${c}`).join(', ')}</>}.
                            </p>
                        </div>
                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post(`/invite/${token}`);
                            }}
                            className="flex flex-col gap-4"
                        >
                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="email" className="text-xs font-semibold">Email</label>
                                <input id="email" value={invitation.email} disabled className="min-h-10 rounded-lg border border-line bg-hover px-3 text-sm text-ink-3" />
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="name" className="text-xs font-semibold">Your name</label>
                                <input id="name" autoComplete="name" required autoFocus value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} className="min-h-10 rounded-lg border border-line-strong bg-transparent px-3 text-sm outline-none focus:border-brand" />
                                <InputError message={form.errors.name} />
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="password" className="text-xs font-semibold">Password</label>
                                <input id="password" type="password" autoComplete="new-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className="min-h-10 rounded-lg border border-line-strong bg-transparent px-3 text-sm outline-none focus:border-brand" />
                                <InputError message={form.errors.password} />
                            </div>
                            <div className="flex flex-col gap-1.5">
                                <label htmlFor="password_confirmation" className="text-xs font-semibold">Confirm password</label>
                                <input id="password_confirmation" type="password" autoComplete="new-password" required value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} className="min-h-10 rounded-lg border border-line-strong bg-transparent px-3 text-sm outline-none focus:border-brand" />
                            </div>
                            <button type="submit" disabled={form.processing} className="min-h-11 rounded-lg bg-brand px-5 text-sm font-semibold text-white hover:bg-brand-hover disabled:opacity-60">
                                Create account
                            </button>
                            <p className="m-0 text-xs text-ink-3">Next you will be asked to set up a passkey so you can sign in without a password.</p>
                        </form>
                    </>
                )}
            </div>
        </div>
    );
}
