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

const URL_PROPERTY_KEYS: Record<string, true> = {
    $current_url: true,
    $session_entry_url: true,
    $session_entry_current_url: true,
    $initial_current_url: true,
    $referrer: true,
    $session_entry_referrer: true,
    $initial_referrer: true,
    $external_click_url: true,
};

const URL_NAMED_KEY = /(?:^|[_-])(?:href|url|src)$/i;

function sanitizeUrlString(value: string): string {
    if (/^https?:\/\//i.test(value)) {
        try {
            const url = new URL(value);
            url.search = '';
            url.hash = '';

            return url.toString();
        } catch {
            return value.replace(/[?#].*$/, '');
        }
    }

    return value.replace(/[?#].*$/, '');
}

function sanitizeElementsChain(value: string): string {
    return value.replace(
        /href="((?:\\.|[^"\\])*)"/g,
        (_match, href: string) => `href="${sanitizeUrlString(href)}"`,
    );
}

function sanitizeStringValue(value: string, key: string | null): string {
    if (key !== null && key.toLowerCase() === '$elements_chain') {
        return sanitizeElementsChain(value);
    }

    if (
        (key !== null &&
            (key in URL_PROPERTY_KEYS || URL_NAMED_KEY.test(key))) ||
        /^https?:\/\//i.test(value)
    ) {
        return sanitizeUrlString(value);
    }

    return value;
}

function sanitizeJsonString(value: string): string {
    if (
        !(
            (value.startsWith('{') && value.endsWith('}')) ||
            (value.startsWith('[') && value.endsWith(']'))
        )
    ) {
        return value;
    }

    try {
        const parsed: unknown = JSON.parse(value);
        const before = JSON.stringify(parsed) ?? value;
        const after =
            JSON.stringify(sanitizeAnalyticsValue(parsed, null)) ?? value;

        return after === before ? value : after;
    } catch {
        return value;
    }
}

function sanitizeAnalyticsValue(value: unknown, key: string | null): unknown {
    if (typeof value === 'string') {
        const sanitized = sanitizeStringValue(value, key);

        return sanitized === value ? sanitizeJsonString(value) : sanitized;
    }

    if (Array.isArray(value)) {
        return value.map((item) => sanitizeAnalyticsValue(item, key));
    }

    if (value !== null && typeof value === 'object') {
        const record = value as Record<string, unknown>;

        for (const childKey of Object.keys(record)) {
            record[childKey] = sanitizeAnalyticsValue(
                record[childKey],
                childKey,
            );
        }

        return record;
    }

    return value;
}

function stripElementText(properties: Record<string, unknown>): void {
    delete properties.$el_text;

    if (!Array.isArray(properties.$elements)) {
        return;
    }

    for (const element of properties.$elements) {
        if (element !== null && typeof element === 'object') {
            delete (element as Record<string, unknown>).$el_text;
        }
    }
}

function sanitizeAnalyticsEvent(event: CaptureResult): CaptureResult {
    event.properties = sanitizeAnalyticsValue(
        event.properties,
        null,
    ) as CaptureResult['properties'];

    if (event.properties) {
        stripElementText(event.properties as Record<string, unknown>);
    }

    if (event.$set) {
        event.$set = sanitizeAnalyticsValue(
            event.$set,
            null,
        ) as CaptureResult['$set'];
    }

    if (event.$set_once) {
        event.$set_once = sanitizeAnalyticsValue(
            event.$set_once,
            null,
        ) as CaptureResult['$set_once'];
    }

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
            advanced_disable_flags: true,
            mask_all_text: true,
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
        advanced_disable_flags: true,
        mask_all_text: true,
        disable_session_recording: true,
        person_profiles: 'identified_only',
        autocapture: 'conservative',
        opt_out_useragent_filter: 'testing-only',
    };
}
