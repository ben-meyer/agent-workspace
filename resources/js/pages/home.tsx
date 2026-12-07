import { Head, Link } from '@inertiajs/react';
import { Hash } from 'lucide-react';
import { PageHeader } from '@/components/workspace/page-header';

export default function Home({ can_create }: { can_create: boolean }) {
    return (
        <>
            <Head title="Home" />
            <PageHeader title="Home" subtitle="Pick a channel to get started" />
            <div className="mx-auto flex max-w-md flex-col items-center gap-4 px-6 py-20 text-center">
                <span className="flex size-12 items-center justify-center rounded-xl bg-brand-soft text-brand">
                    <Hash className="size-6" aria-hidden />
                </span>
                <h2 className="m-0 font-display text-lg font-semibold">You are not in any channels yet</h2>
                <p className="m-0 text-sm text-ink-3">
                    Channels are where you talk to your team and wake agents with an @mention.
                </p>
                <div className="flex flex-wrap justify-center gap-3">
                    {can_create && (
                        <Link href="/channels/create" className="inline-flex min-h-10 items-center rounded-lg bg-brand px-5 text-sm font-semibold text-white hover:bg-brand-hover">
                            Create a channel
                        </Link>
                    )}
                    <Link href="/channels" className="inline-flex min-h-10 items-center rounded-lg border border-line-strong px-5 text-sm font-medium hover:bg-hover">
                        Browse channels
                    </Link>
                </div>
            </div>
        </>
    );
}
