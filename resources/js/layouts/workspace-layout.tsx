import { Link, router, usePage } from '@inertiajs/react';
import { useEcho } from '@laravel/echo-react';
import {
    Bot,
    BookOpen,
    Inbox,
    Menu,
    Plug,
    Plus,
    ScrollText,
    Sparkles,
    Settings,
    Users,
    X,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { CommandPalette } from '@/components/workspace/command-palette';
import { MemberAvatar } from '@/components/workspace/member-avatar';
import { cn } from '@/lib/utils';

/**
 * Workspace shell from docs/design: a quiet 248px sidebar (Needs you, Agents, Knowledge,
 * Channels, Direct, the signed-in human) and a main area. On mobile the sidebar becomes a drawer
 * and primary actions stay within thumb reach.
 *
 * URL contract used by the sidebar (each slice implements its own pages):
 *   /inbox · /agents · /knowledge · /channels/{id} · /people · /tools · /skills · /audit · /settings/profile
 */
export default function WorkspaceLayout({ children }: { children: ReactNode }) {
    const { auth, workspace } = usePage().props;
    const [open, setOpen] = useState(false);
    const url = usePage().url;

    useEffect(() => router.on('navigate', () => setOpen(false)), []);

    // Live inbox count and sidebar refresh.
    useEcho<{ pending: number }>(
        `App.Models.User.${auth.user?.id}`,
        '.inbox.updated',
        () => router.reload({ only: ['workspace'] }),
    );

    const isOn = (prefix: string) =>
        url === prefix || url.startsWith(prefix + '/') || url.startsWith(prefix + '?');

    const sidebar = (
        <nav
            aria-label="Workspace"
            className="flex h-full w-[248px] flex-col gap-[22px] overflow-y-auto border-r border-line bg-sidebar px-3 py-4"
        >
            <div className="flex items-center gap-2.5 px-2.5 py-1">
                <div className="flex size-7 items-center justify-center rounded-lg bg-brand font-display text-sm font-semibold text-white shadow-[0_0_0_3px_rgba(43,89,255,.15)]">
                    W
                </div>
                <span className="font-display text-[15px] font-semibold">
                    Workspace
                </span>
                <button
                    type="button"
                    onClick={() => setOpen(false)}
                    className="ml-auto rounded-md p-1 text-ink-3 hover:bg-hover lg:hidden"
                    aria-label="Close menu"
                >
                    <X className="size-4" />
                </button>
            </div>

            <div className="flex flex-col gap-0.5">
                <NavLink href="/inbox" on={isOn('/inbox')} icon={<Inbox className="size-4" />}>
                    <span className="flex-1">Needs you</span>
                    {!!workspace?.pending_approvals && (
                        <span className="flex h-5 min-w-5 items-center justify-center rounded-full bg-attention px-1.5 text-xs font-semibold text-white">
                            {workspace.pending_approvals}
                        </span>
                    )}
                </NavLink>
                <NavLink href="/agents" on={isOn('/agents')} icon={<Bot className="size-4" />}>
                    Agents
                </NavLink>
                {auth.role !== 'guest' && (
                    <NavLink
                        href="/knowledge"
                        on={isOn('/knowledge')}
                        icon={<BookOpen className="size-4" />}
                    >
                        Knowledge
                    </NavLink>
                )}
            </div>

            <div className="flex flex-col gap-0.5">
                <div className="mb-1.5 flex items-center justify-between px-2.5">
                    <span className="text-[11px] font-semibold tracking-[.06em] text-muted-foreground uppercase">
                        Channels
                    </span>
                    {auth.role !== 'guest' && (
                        <Link
                            href="/channels/create"
                            className="rounded p-0.5 text-ink-3 hover:bg-hover hover:text-ink"
                            aria-label="New channel"
                        >
                            <Plus className="size-3.5" />
                        </Link>
                    )}
                </div>
                {workspace?.channels.map((c) => (
                    <NavLink key={c.id} href={`/channels/${c.id}`} on={isOn(`/channels/${c.id}`)}>
                        <span className="text-ink-4">#</span>
                        <span className={cn('truncate', c.unread && 'font-semibold text-ink')}>
                            {c.name}
                        </span>
                    </NavLink>
                ))}
            </div>

            {!!workspace?.dms.length && (
                <div className="flex flex-col gap-0.5">
                    <div className="mb-1.5 px-2.5 text-[11px] font-semibold tracking-[.06em] text-muted-foreground uppercase">
                        Direct
                    </div>
                    {workspace.dms.map((c) => (
                        <NavLink key={c.id} href={`/channels/${c.id}`} on={isOn(`/channels/${c.id}`)}>
                            {c.dm_member && <MemberAvatar member={c.dm_member} size="xs" showStatus />}
                            <span className={cn('truncate', c.unread && 'font-semibold text-ink')}>
                                {c.name}
                            </span>
                        </NavLink>
                    ))}
                </div>
            )}

            <div className="mt-auto flex flex-col gap-0.5">
                {auth.role !== 'guest' && (
                    <NavLink href="/people" on={isOn('/people')} icon={<Users className="size-4" />}>
                        People
                    </NavLink>
                )}
                {auth.role === 'owner' && (
                    <>
                        <NavLink href="/tools" on={isOn('/tools')} icon={<Plug className="size-4" />}>
                            Tools
                        </NavLink>
                        <NavLink href="/skills" on={isOn('/skills')} icon={<Sparkles className="size-4" />}>
                            Skills
                        </NavLink>
                        <NavLink href="/audit" on={isOn('/audit')} icon={<ScrollText className="size-4" />}>
                            Audit log
                        </NavLink>
                    </>
                )}
                <NavLink
                    href="/settings/profile"
                    on={isOn('/settings')}
                    icon={<Settings className="size-4" />}
                >
                    Settings
                </NavLink>
                {auth.member && (
                    <div className="mt-2 flex items-center gap-2.5 border-t border-line px-2.5 pt-3">
                        <MemberAvatar member={auth.member} size="sm" />
                        <div className="flex min-w-0 flex-col">
                            <span className="truncate text-sm font-semibold">
                                {auth.member.name}
                            </span>
                            <span className="text-xs text-ink-3 capitalize">{auth.role}</span>
                        </div>
                    </div>
                )}
            </div>
        </nav>
    );

    return (
        <div className="flex min-h-svh bg-canvas text-ink">
            <div className="sticky top-0 hidden h-svh shrink-0 lg:block">{sidebar}</div>

            {open && (
                <div className="fixed inset-0 z-50 flex lg:hidden">
                    <div className="h-full shadow-xl">{sidebar}</div>
                    <button
                        type="button"
                        className="flex-1 bg-black/30"
                        aria-label="Close menu"
                        onClick={() => setOpen(false)}
                    />
                </div>
            )}

            <main className="flex min-w-0 flex-1 flex-col">
                <div className="flex items-center gap-2 border-b border-line bg-white px-3 py-2 lg:hidden dark:bg-canvas">
                    <button
                        type="button"
                        onClick={() => setOpen(true)}
                        className="rounded-md p-2 text-ink-2 hover:bg-hover"
                        aria-label="Open menu"
                    >
                        <Menu className="size-5" />
                    </button>
                    <span className="font-display font-semibold">Workspace</span>
                    {!!workspace?.pending_approvals && (
                        <Link
                            href="/inbox"
                            className="ml-auto rounded-full bg-attention px-2.5 py-1 text-xs font-semibold text-white"
                        >
                            {workspace.pending_approvals} need you
                        </Link>
                    )}
                </div>
                {children}
            </main>
            <CommandPalette />
        </div>
    );
}

function NavLink({
    href,
    on,
    icon,
    children,
}: {
    href: string;
    on: boolean;
    icon?: ReactNode;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            prefetch
            className={cn(
                'flex min-h-9 items-center gap-2.5 rounded-lg px-2.5 text-sm text-ink-2 no-underline transition-colors hover:bg-hover hover:text-ink',
                on && 'bg-brand-soft font-semibold text-brand-hover hover:bg-brand-soft hover:text-brand-hover',
            )}
            aria-current={on ? 'page' : undefined}
        >
            {icon && <span className={cn('text-ink-3', on && 'text-brand-hover')}>{icon}</span>}
            {children}
        </Link>
    );
}
