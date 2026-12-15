import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

import AnalyticsBootstrap from '@/components/analytics-bootstrap';
import { Toaster } from '@/components/ui/sonner';
import { useAppTheme } from '@/lib/useAppTheme';
import { home } from '@/routes';

export default function AuthLayout({
    children,
    wide = false,
}: {
    children: ReactNode;
    wide?: boolean;
}) {
    useAppTheme();

    return (
        <div className="auth-page flex min-h-screen flex-col items-center justify-center gap-8 bg-background px-5 py-12 text-foreground">
            <AnalyticsBootstrap />
            <Link
                href={home.url()}
                className="font-serif text-3xl tracking-tight"
            >
                Artfct
            </Link>
            <main className={wide ? 'w-full max-w-4xl' : 'w-full max-w-sm'}>
                {children}
            </main>
            <Toaster />
        </div>
    );
}
