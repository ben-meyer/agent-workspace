import { router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import type { PersonOption } from './types';
import { Section } from './ui';

type Policy = 'principal' | 'channel' | 'named';

/** Who can wake this agent (SPEC: wake permissions). Personal: principal, optionally named people. Workspace: channel or named. */
export function WakePermissions({
    agentId,
    agentName,
    personal,
    principalName,
    policy,
    memberIds,
    people,
    editable,
}: {
    agentId: number;
    agentName: string;
    personal: boolean;
    principalName?: string | null;
    policy: Policy;
    memberIds: number[];
    people: PersonOption[];
    editable: boolean;
}) {
    const [value, setValue] = useState<Policy>(policy);
    const [named, setNamed] = useState<number[]>(memberIds);
    const [saving, setSaving] = useState(false);

    const options: { id: Policy; label: string; hint: string }[] = personal
        ? [
              {
                  id: 'principal',
                  label: 'Only me',
                  hint: principalName ?? 'The person who connected it',
              },
              {
                  id: 'named',
                  label: 'Me and named people',
                  hint: 'Only the people listed below, as well as you',
              },
          ]
        : [
              {
                  id: 'channel',
                  label: 'Anyone in its channels',
                  hint: 'Anyone who can post where it is a member',
              },
              {
                  id: 'named',
                  label: 'Named people',
                  hint: 'Only the people listed below (Ben can always wake it)',
              },
          ];

    const dirty =
        value !== policy ||
        [...named].sort().join() !== [...memberIds].sort().join();
    const available = people.filter((p) => !named.includes(p.member_id));

    const save = () => {
        setSaving(true);
        router.patch(
            `/agents/${agentId}`,
            { wake_policy: value, wake_member_ids: value === 'named' ? named : [] },
            { preserveScroll: true, onFinish: () => setSaving(false) },
        );
    };

    return (
        <Section
            id="h-wake"
            title={`Who can wake ${agentName}`}
            description={`${agentName} works with its own accounts and tools, so choose who can set it going.`}
        >
            <div role="radiogroup" aria-labelledby="h-wake" className="flex flex-col gap-2">
                {options.map((o) => {
                    const on = value === o.id;

                    return (
                        <button
                            key={o.id}
                            type="button"
                            role="radio"
                            aria-checked={on}
                            disabled={!editable}
                            onClick={() => setValue(o.id)}
                            className={cn(
                                'flex items-start gap-3 rounded-[10px] border px-3.5 py-3 text-left text-sm disabled:cursor-default',
                                on ? 'border-brand bg-[#F2F5FF] dark:bg-brand-soft' : 'border-line bg-white dark:bg-card',
                            )}
                        >
                            <span
                                className={cn(
                                    'mt-px flex size-[18px] shrink-0 items-center justify-center rounded-full border-2',
                                    on ? 'border-brand' : 'border-[#C5CAD4]',
                                )}
                            >
                                <span className={cn('size-2 rounded-full', on ? 'bg-brand' : 'bg-transparent')} />
                            </span>
                            <span className="flex flex-col gap-0.5">
                                <span className="font-semibold">{o.label}</span>
                                <span className="text-[13px] text-ink-3">{o.hint}</span>
                            </span>
                        </button>
                    );
                })}
            </div>

            {value === 'named' && (
                <div className="flex flex-wrap items-center gap-2">
                    {named.map((id) => {
                        const p = people.find((x) => x.member_id === id);

                        return (
                            <span
                                key={id}
                                className="inline-flex items-center gap-1.5 rounded-full bg-[#F1F3F7] py-1 pr-2.5 pl-1 text-[13px] dark:bg-hover"
                            >
                                <span
                                    className="flex size-[22px] items-center justify-center rounded-full text-[10px] font-semibold text-white"
                                    style={{ backgroundColor: p?.avatar_color ?? '#5B6475' }}
                                >
                                    {p?.initials ?? '?'}
                                </span>
                                {p?.name ?? `Member ${id}`}
                                {editable && (
                                    <button
                                        type="button"
                                        aria-label={`Remove ${p?.name ?? 'person'}`}
                                        onClick={() => setNamed(named.filter((n) => n !== id))}
                                        className="rounded-full p-0.5 text-ink-3 hover:bg-line"
                                    >
                                        <X className="size-3" />
                                    </button>
                                )}
                            </span>
                        );
                    })}
                    {named.length === 0 && (
                        <span className="text-[13px] text-ink-3">Nobody added yet.</span>
                    )}
                    {editable && available.length > 0 && (
                        <select
                            aria-label="Add person"
                            value=""
                            onChange={(e) => e.target.value && setNamed([...named, Number(e.target.value)])}
                            className="h-8 rounded-lg border border-line-strong bg-white px-2 text-[13px] dark:bg-card"
                        >
                            <option value="">Add person…</option>
                            {available.map((p) => (
                                <option key={p.member_id} value={p.member_id}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                    )}
                </div>
            )}

            <span className="text-[13px] text-ink-3">
                Anyone else who mentions {agentName} sees who can wake it. Agents can always hand work to it.
            </span>
            {editable && (
                <div>
                    <Button type="button" onClick={save} disabled={!dirty || saving}>
                        Save who can wake
                    </Button>
                </div>
            )}
        </Section>
    );
}
