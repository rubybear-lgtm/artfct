import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

import { initAnalytics } from '@/lib/analytics';

type AnalyticsShared = {
    enabled: boolean;
    apiKey: string | null;
    host: string | null;
    environment: string | null;
};

type AnalyticsPageProps = {
    analytics?: AnalyticsShared;
    auth?: { user?: { id: number | string } | null };
    currentTeam?: {
        id?: number;
        slug: string;
        name?: string;
        plan?: string;
        isPersonal?: boolean;
    } | null;
    [key: string]: unknown;
};

/**
 * Boots browser PostHog from shared Inertia props.
 *
 * Must run in every shell layout. Page-level `.layout` assignments replace
 * `createInertiaApp`'s default layout rather than nesting under it, so
 * analytics cannot live only on MetaLayout (RUB-671: public `/a/*` used
 * ViewerLayout and never called `initAnalytics`).
 *
 * Keep this on the host page shells only — never inside the sandboxed
 * artifact iframe (`/p/*` Worker hosts).
 */
export default function AnalyticsBootstrap() {
    const { analytics, auth, currentTeam } =
        usePage<AnalyticsPageProps>().props;

    useEffect(() => {
        initAnalytics(analytics, auth?.user, currentTeam ?? null);
    }, [analytics, auth?.user, currentTeam]);

    return null;
}
