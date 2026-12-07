import { Head } from '@inertiajs/react';
import { PageHeader } from '@/components/workspace/page-header';

export default function Home() {
    return (
        <>
            <Head title="Home" />
            <PageHeader title="Home" subtitle="Pick a channel to get started" />
        </>
    );
}
