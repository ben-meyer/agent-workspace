import { router, usePage } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';

type Command = { label: string; hint: string; href: string };

/**
 * Keyboard-first navigation: ⌘K / Ctrl+K opens, type to filter, ↑↓ to move, Enter to go.
 * Also: "g i" inbox, "g a" agents, "g k" knowledge.
 */
export function CommandPalette() {
    const { workspace, auth } = usePage().props;
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(0);
    const lastKey = useRef<{ key: string; at: number } | null>(null);

    const commands = useMemo<Command[]>(() => {
        const list: Command[] = [
            { label: 'Needs you', hint: 'Inbox', href: '/inbox' },
            { label: 'Agents', hint: 'Org chart', href: '/agents' },
        ];
        if (auth.role !== 'guest') {
            list.push({ label: 'Knowledge', hint: 'Knowledge bases', href: '/knowledge' });
            list.push({ label: 'People', hint: 'Members and invites', href: '/people' });
        }
        if (auth.can_build_agents) {
            list.push({ label: 'New native agent', hint: 'Agent builder', href: '/agents/create' });
        }
        if (auth.role === 'owner') {
            list.push({ label: 'Audit log', hint: 'Everything that happened', href: '/audit' });
        }
        workspace?.channels.forEach((c) =>
            list.push({ label: `#${c.name}`, hint: 'Channel', href: `/channels/${c.id}` }),
        );
        workspace?.dms.forEach((c) =>
            list.push({ label: c.name, hint: 'Direct message', href: `/channels/${c.id}` }),
        );
        list.push({ label: 'Settings', hint: 'Profile and security', href: '/settings/profile' });

        return list;
    }, [workspace, auth]);

    const filtered = commands.filter((c) =>
        (c.label + ' ' + c.hint).toLowerCase().includes(query.toLowerCase()),
    );

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            const target = e.target as HTMLElement;
            const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable;
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setOpen((o) => !o);
                return;
            }
            if (typing || e.metaKey || e.ctrlKey || e.altKey) return;
            const prev = lastKey.current;
            if (prev?.key === 'g' && Date.now() - prev.at < 800) {
                const map: Record<string, string> = { i: '/inbox', a: '/agents', k: '/knowledge' };
                if (map[e.key]) {
                    router.visit(map[e.key]);
                }
                lastKey.current = null;
                return;
            }
            lastKey.current = { key: e.key, at: Date.now() };
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const go = (c: Command | undefined) => {
        if (!c) return;
        setOpen(false);
        setQuery('');
        router.visit(c.href);
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogContent className="gap-0 overflow-hidden p-0 sm:max-w-lg">
                <DialogTitle className="sr-only">Command palette</DialogTitle>
                <div className="flex items-center gap-2 border-b border-line px-4">
                    <Search className="size-4 text-ink-3" />
                    <input
                        autoFocus
                        value={query}
                        onChange={(e) => {
                            setQuery(e.target.value);
                            setIndex(0);
                        }}
                        onKeyDown={(e) => {
                            if (e.key === 'ArrowDown') {
                                e.preventDefault();
                                setIndex((i) => Math.min(i + 1, filtered.length - 1));
                            } else if (e.key === 'ArrowUp') {
                                e.preventDefault();
                                setIndex((i) => Math.max(i - 1, 0));
                            } else if (e.key === 'Enter') {
                                go(filtered[index]);
                            }
                        }}
                        placeholder="Jump to a channel, agent or page…"
                        className="h-12 flex-1 bg-transparent text-sm outline-none placeholder:text-ink-4"
                    />
                </div>
                <ul className="max-h-80 overflow-y-auto p-1.5" role="listbox">
                    {filtered.map((c, i) => (
                        <li key={c.href + c.label}>
                            <button
                                type="button"
                                onMouseEnter={() => setIndex(i)}
                                onClick={() => go(c)}
                                className={cn(
                                    'flex w-full items-center justify-between rounded-md px-3 py-2 text-left text-sm',
                                    i === index ? 'bg-brand-soft text-brand-hover' : 'text-ink-2',
                                )}
                            >
                                <span className="font-medium">{c.label}</span>
                                <span className="text-xs text-ink-4">{c.hint}</span>
                            </button>
                        </li>
                    ))}
                    {filtered.length === 0 && (
                        <li className="px-3 py-6 text-center text-sm text-ink-3">No matches</li>
                    )}
                </ul>
            </DialogContent>
        </Dialog>
    );
}
