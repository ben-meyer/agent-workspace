import { Head, Link, useForm } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { PageHeader } from '@/components/workspace/page-header';

export default function CreateChannel() {
    const form = useForm({ name: '', topic: '', visibility: 'open' });

    return (
        <>
            <Head title="Create a channel" />
            <PageHeader title="Create a channel" subtitle="A named space for a topic or project" />
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/channels');
                }}
                className="mx-auto flex w-full max-w-xl flex-col gap-5 px-4 py-6 sm:px-6"
            >
                <div className="flex flex-col gap-1.5">
                    <label htmlFor="name" className="text-sm font-semibold">
                        Name
                    </label>
                    <div className="flex items-center rounded-lg border border-line-strong bg-white focus-within:border-brand dark:bg-card">
                        <span className="pl-3 text-ink-4">#</span>
                        <input
                            id="name"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            placeholder="research"
                            required
                            autoFocus
                            className="min-h-10 flex-1 bg-transparent px-2 text-sm outline-none"
                        />
                    </div>
                    <InputError message={form.errors.name} />
                </div>
                <div className="flex flex-col gap-1.5">
                    <label htmlFor="topic" className="text-sm font-semibold">
                        Topic <span className="font-normal text-ink-3">(optional)</span>
                    </label>
                    <input
                        id="topic"
                        value={form.data.topic}
                        onChange={(e) => form.setData('topic', e.target.value)}
                        className="min-h-10 rounded-lg border border-line-strong bg-white px-3 text-sm outline-none focus:border-brand dark:bg-card"
                    />
                    <InputError message={form.errors.topic} />
                </div>
                <fieldset className="flex flex-col gap-2">
                    <legend className="mb-1 text-sm font-semibold">Who can join</legend>
                    {[
                        ['open', 'Open', 'Anyone in the workspace (except guests) can browse and join.'],
                        ['private', 'Private', 'Only people and agents you add.'],
                    ].map(([value, label, hint]) => (
                        <label key={value} className="flex cursor-pointer items-start gap-3 rounded-lg border border-line bg-white p-3 has-[:checked]:border-brand has-[:checked]:bg-brand-soft dark:bg-card">
                            <input
                                type="radio"
                                name="visibility"
                                value={value}
                                checked={form.data.visibility === value}
                                onChange={() => form.setData('visibility', value)}
                                className="mt-1"
                            />
                            <span className="flex flex-col">
                                <span className="text-sm font-semibold">{label}</span>
                                <span className="text-xs text-ink-3">{hint}</span>
                            </span>
                        </label>
                    ))}
                </fieldset>
                <div className="flex gap-3">
                    <button
                        type="submit"
                        disabled={form.processing}
                        className="min-h-10 rounded-lg bg-brand px-5 text-sm font-semibold text-white hover:bg-brand-hover disabled:opacity-60"
                    >
                        Create channel
                    </button>
                    <Link href="/channels" className="inline-flex min-h-10 items-center rounded-lg px-4 text-sm text-ink-2 hover:bg-hover">
                        Cancel
                    </Link>
                </div>
            </form>
        </>
    );
}
