import posthog from 'posthog-js';
import type { CaptureResult } from 'posthog-js';

type AnalyticsConfig = {
    enabled: boolean;
    apiKey: string | null;
    host: string | null;
    environment: string | null;
};

type AnalyticsUser = {
    id: number | string;
};

type AnalyticsTeam = {
    id?: number;
    slug: string;
    name?: string;
    plan?: string;
    isPersonal?: boolean;
} | null;

let initialized = false;

const URL_PROPERTY_KEYS = [
    '$current_url',
    '$session_entry_url',
    '$session_entry_current_url',
    '$initial_current_url',
    '$referrer',
    '$session_entry_referrer',
    '$initial_referrer',
];

function sanitizeUrlProperty(value: unknown): unknown {
    if (typeof value !== 'string' || !/^https?:\/\//i.test(value)) {
        return value;
    }

    try {
        const url = new URL(value);
        url.search = '';
        url.hash = '';

        return url.toString();
    } catch {
        return value;
    }
}

function scrubUrlProperties(
    properties: Record<string, unknown> | undefined,
): void {
    if (!properties) {
        return;
    }

    for (const key of URL_PROPERTY_KEYS) {
        if (key in properties) {
            properties[key] = sanitizeUrlProperty(properties[key]);
        }
    }

    for (const key of ['$set', '$set_once']) {
        const nested = properties[key];

        if (nested !== null && typeof nested === 'object') {
            scrubUrlProperties(nested as Record<string, unknown>);
        }
    }
}

function sanitizeAnalyticsEvent(event: CaptureResult): CaptureResult {
    scrubUrlProperties(event.properties);
    scrubUrlProperties(event.$set);
    scrubUrlProperties(event.$set_once);

    return event;
}

/**
 * Browser PostHog for the Laravel app and marketing pages only.
 * Never load this on Worker `/p/*` artifact hosts.
 *
 * Cookieless/memory persistence for anonymous visitors (no consent banner).
 * Session replay off; autocapture conservative.
 *
 * Init runs once; identify/group update on later Inertia navigations so team
 * switches keep the PostHog group in sync.
 */
export function initAnalytics(
    config: AnalyticsConfig | undefined,
    user?: AnalyticsUser | null,
    team?: AnalyticsTeam,
): void {
    if (!config?.enabled || !config.apiKey) {
        return;
    }

    if (!initialized) {
        posthog.init(config.apiKey, {
            api_host: config.host || 'https://us.i.posthog.com',
            // Memory persistence avoids a tracking cookie for anonymous visitors.
            persistence: 'memory',
            capture_pageview: true,
            capture_pageleave: true,
            autocapture: {
                dom_event_allowlist: ['click'],
                url_allowlist: [window.location.origin],
                element_allowlist: ['button', 'a'],
            },
            disable_session_recording: true,
            person_profiles: 'identified_only',
            before_send: sanitizeAnalyticsEvent,
            // Pest / Playwright headless Chrome looks like a bot; keep production
            // filtering, but allow capture in the testing environment (RUB-671).
            opt_out_useragent_filter: config.environment === 'testing',
        });

        posthog.register({
            environment: config.environment || 'local',
        });

        // Expose for browser verification and the PostHog toolbar; the npm
        // entry does not always assign window.posthog the way the snippet does.
        (window as Window & { posthog?: typeof posthog }).posthog = posthog;

        initialized = true;
    }

    if (user?.id != null) {
        posthog.identify(String(user.id));
    }

    if (team?.slug) {
        posthog.group('team', team.slug, {
            name: team.name,
            plan: team.plan,
            is_personal: team.isPersonal ?? false,
            team_id: team.id,
            team_slug: team.slug,
        });
    }
}

export function analyticsInitOptionsSnapshot(): Record<string, unknown> {
    return {
        persistence: 'memory',
        capture_pageview: true,
        disable_session_recording: true,
        person_profiles: 'identified_only',
        autocapture: 'conservative',
        opt_out_useragent_filter: 'testing-only',
    };
}
