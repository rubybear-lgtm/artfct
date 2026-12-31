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

const NON_UTM_CAMPAIGN_KEYS: Record<string, true> = {
    $fbc: true,
    $fbp: true,
    _kx: true,
    bfcid: true,
    dclid: true,
    epik: true,
    fbclid: true,
    gad_source: true,
    gbraid: true,
    gclid: true,
    gclsrc: true,
    igshid: true,
    irclid: true,
    li_fat_id: true,
    mc_cid: true,
    msclkid: true,
    oppref: true,
    qclid: true,
    rdt_cid: true,
    sccid: true,
    ttclid: true,
    twclid: true,
    wbraid: true,
};

const ELEMENT_ATTRIBUTE_IGNORELIST = [
    'alt',
    'aria-description',
    'aria-label',
    'aria-roledescription',
    'aria-valuetext',
    'placeholder',
    'srcset',
    'style',
    'title',
    'value',
];

const URL_NAME_PATTERN = /(?:^|[_-])(?:href|url|src)$/i;

const URL_ATTRIBUTE_NAMES: Record<string, true> = {
    action: true,
    background: true,
    cite: true,
    formaction: true,
    href: true,
    longdesc: true,
    manifest: true,
    ping: true,
    poster: true,
    profile: true,
    src: true,
    usemap: true,
};

function shouldSanitizeAttribute(key: string, value: string): boolean {
    const attributeName = (
        key.startsWith('attr__') ? key.slice('attr__'.length) : key
    ).toLowerCase();

    return (
        attributeName in URL_ATTRIBUTE_NAMES ||
        URL_NAME_PATTERN.test(attributeName) ||
        /^https?:\/\//i.test(value) ||
        value.startsWith('/') ||
        value.startsWith('./') ||
        value.startsWith('../') ||
        value.startsWith('?') ||
        value.startsWith('#')
    );
}

function isMaskedElementAttributeKey(key: string): boolean {
    if (!key.startsWith('attr__')) {
        return false;
    }

    const attributeName = key.slice('attr__'.length).toLowerCase();

    return (
        attributeName.startsWith('data-') ||
        ELEMENT_ATTRIBUTE_IGNORELIST.includes(attributeName)
    );
}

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
        /([A-Za-z0-9_$-]+)="((?:\\.|[^"\\])*)"/g,
        (_match, key: string, attrValue: string) => {
            if (key === 'text' || isMaskedElementAttributeKey(key)) {
                return '';
            }

            return shouldSanitizeAttribute(key, attrValue)
                ? `${key}="${sanitizeUrlString(attrValue)}"`
                : _match;
        },
    );
}

function sanitizeStringValue(value: string, key: string | null): string {
    if (key !== null && key.toLowerCase() === '$elements_chain') {
        return sanitizeElementsChain(value);
    }

    if (key !== null) {
        const attributeName = key.toLowerCase().replace(/^attr__/, '');

        if (
            key in URL_PROPERTY_KEYS ||
            attributeName in URL_ATTRIBUTE_NAMES ||
            URL_NAME_PATTERN.test(attributeName)
        ) {
            return sanitizeUrlString(value);
        }
    }

    if (/^https?:\/\//i.test(value)) {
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

function sanitizeCapturedElements(properties: Record<string, unknown>): void {
    if (Array.isArray(properties.$elements)) {
        for (const element of properties.$elements) {
            if (element === null || typeof element !== 'object') {
                continue;
            }

            const record = element as Record<string, unknown>;
            delete record.$el_text;

            for (const key of Object.keys(record)) {
                if (!key.startsWith('attr__')) {
                    continue;
                }

                if (isMaskedElementAttributeKey(key)) {
                    delete record[key];
                    continue;
                }

                const value = record[key];

                if (
                    typeof value === 'string' &&
                    shouldSanitizeAttribute(key, value)
                ) {
                    record[key] = sanitizeUrlString(value);
                }
            }
        }
    }

    if (typeof properties.$elements_chain === 'string') {
        properties.$elements_chain = sanitizeElementsChain(
            properties.$elements_chain,
        );
    }
}

function stripCampaignProperties(properties: Record<string, unknown>): void {
    for (const key of Object.keys(properties)) {
        const normalizedKey = key
            .replace(/^\$initial_/, '')
            .replace(/^\$session_entry_/, '')
            .toLowerCase();

        if (
            normalizedKey === 'ph_keyword' ||
            NON_UTM_CAMPAIGN_KEYS[normalizedKey] === true
        ) {
            delete properties[key];
        }
    }
}

function sanitizeAnalyticsEvent(event: CaptureResult): CaptureResult {
    event.properties = sanitizeAnalyticsValue(
        event.properties,
        null,
    ) as CaptureResult['properties'];

    if (event.properties) {
        const properties = event.properties as Record<string, unknown>;
        stripCampaignProperties(properties);
        sanitizeCapturedElements(properties);
    }

    if (event.$set) {
        event.$set = sanitizeAnalyticsValue(
            event.$set,
            null,
        ) as CaptureResult['$set'];
        stripCampaignProperties(event.$set as Record<string, unknown>);
    }

    if (event.$set_once) {
        event.$set_once = sanitizeAnalyticsValue(
            event.$set_once,
            null,
        ) as CaptureResult['$set_once'];
        stripCampaignProperties(event.$set_once as Record<string, unknown>);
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
            disable_compression: config.environment === 'testing',
            autocapture: {
                dom_event_allowlist: ['click'],
                url_allowlist: [window.location.origin],
                element_allowlist: ['button', 'a'],
                element_attribute_ignorelist: ELEMENT_ATTRIBUTE_IGNORELIST,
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

/** Explicit blog CTA funnel event (connect, signup/trial, GitHub). */
export const CONTENT_CTA_CLICKED = 'content_cta_clicked';

export type ContentCtaKind = 'connect' | 'signup' | 'github';

/**
 * Classify a link as a marketing CTA destination, or null when it is not.
 * Sign-up links share the /login path with returning sign-ins and differ only
 * by screen_hint, so a plain /login link is not a signup CTA. Query strings
 * are stripped from the recorded destination.
 */
export function classifyContentCtaHref(
    href: string,
    pageOrigin: string = typeof window !== 'undefined'
        ? window.location.origin
        : '',
): ContentCtaKind | null {
    const trimmed = href.trim();

    if (
        trimmed === '' ||
        trimmed.startsWith('#') ||
        trimmed.startsWith('mailto:') ||
        trimmed.startsWith('tel:') ||
        trimmed.startsWith('javascript:')
    ) {
        return null;
    }

    let url: URL;

    try {
        url = new URL(trimmed, pageOrigin || 'https://artfct.dev');
    } catch {
        return null;
    }

    const host = url.hostname.toLowerCase();

    if (host === 'github.com' || host.endsWith('.github.com')) {
        return 'github';
    }

    const sameOrigin =
        pageOrigin !== '' &&
        (url.origin === pageOrigin ||
            host === 'artfct.dev' ||
            host.endsWith('.artfct.dev'));

    if (!sameOrigin && pageOrigin !== '') {
        return null;
    }

    const path = url.pathname.replace(/\/+$/, '') || '/';

    if (path === '/connect' || path.startsWith('/connect/')) {
        return 'connect';
    }

    if (
        path === '/signup' ||
        (path === '/login' && url.searchParams.get('screen_hint') === 'sign-up')
    ) {
        return 'signup';
    }

    return null;
}

export function captureContentCtaClicked(properties: {
    source_path: string;
    destination: string;
    destination_kind: ContentCtaKind;
}): void {
    if (!initialized) {
        return;
    }

    posthog.capture(CONTENT_CTA_CLICKED, {
        source_path: properties.source_path,
        destination: sanitizeUrlString(properties.destination),
        destination_kind: properties.destination_kind,
    });
}

/**
 * Capture content_cta_clicked for connect / signup / GitHub links under root.
 * The trial button shares its /login URL with "Sign in", so it is marked with
 * data-content-cta="signup" instead of being recognized by its address.
 * Returns an unsubscribe function.
 */
export function bindContentCtaTracking(
    root: ParentNode = document,
    pageOrigin: string = typeof window !== 'undefined'
        ? window.location.origin
        : '',
): () => void {
    const onClick = (event: Event): void => {
        if (!(event.target instanceof Element)) {
            return;
        }

        const anchor = event.target.closest('a');

        if (!(anchor instanceof HTMLAnchorElement)) {
            return;
        }

        const href = anchor.getAttribute('href');

        if (href === null) {
            return;
        }

        const kind =
            anchor.dataset.contentCta === 'signup'
                ? 'signup'
                : classifyContentCtaHref(href, pageOrigin);

        if (kind === null) {
            return;
        }

        let destination = href;

        try {
            destination = new URL(
                href,
                pageOrigin || 'https://artfct.dev',
            ).toString();
        } catch {
            destination = href;
        }

        captureContentCtaClicked({
            source_path:
                typeof window !== 'undefined' ? window.location.pathname : '/',
            destination,
            destination_kind: kind,
        });
    };

    root.addEventListener('click', onClick);

    return () => {
        root.removeEventListener('click', onClick);
    };
}
