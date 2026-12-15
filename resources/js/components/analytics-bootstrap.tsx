import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';

import { initAnalytics } from '@/lib/analytics';
import type { SharedProps } from '@/types/shared';

export default function AnalyticsBootstrap() {
    const { analytics, auth, currentTeam } = usePage<SharedProps>().props;

    useEffect(() => {
        initAnalytics(analytics, auth.user, currentTeam ?? null);
    }, [analytics, auth.user, currentTeam]);

    return null;
}
