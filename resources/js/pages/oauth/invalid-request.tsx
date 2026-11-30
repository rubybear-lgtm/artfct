import { Head, Link } from '@inertiajs/react';

import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { docs, home } from '@/routes';

interface Props {
    field: string | null;
    detail: string | null;
}

export default function InvalidRequest({ detail }: Props) {
    return (
        <>
            <Head title="Connection link not valid" />
            <h1
                className="mb-2 font-serif text-3xl tracking-tight"
                data-testid="oauth-invalid-request"
            >
                This connection link is invalid or has expired
            </h1>
            <p className="mb-4 text-sm text-muted-foreground">
                Artfct could not start this connection, so nothing was
                connected. Start it again from your AI tool, or follow the setup
                guide to get a fresh link.
            </p>
            {detail && (
                <p className="mb-6 rounded-lg border border-border px-3 py-2 text-sm">
                    <span className="eyebrow mr-2">Reason</span>
                    {detail}
                </p>
            )}
            <div className="flex flex-col gap-3">
                <Button asChild>
                    <Link href={`${docs.url()}#mcp`}>Open the setup guide</Link>
                </Button>
                <Button asChild variant="outline">
                    <Link href={home.url()}>Go to Artfct</Link>
                </Button>
            </div>
        </>
    );
}

InvalidRequest.layout = (page: React.ReactNode) => (
    <AuthLayout>{page}</AuthLayout>
);
