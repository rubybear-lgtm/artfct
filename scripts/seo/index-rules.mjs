/**
 * Decides what the index watcher does with each page. Pure: no network, no clock.
 */

import { createHash } from 'node:crypto';

/** Days a changed page gets to be recrawled on its own before it is queued. */
export const GRACE_DAYS = 7;

export const OWNER = 'index-watch';

const DAY_MS = 86_400_000;

const FETCHABLE = new Set(['SUCCESSFUL', 'PAGE_FETCH_STATE_UNSPECIFIED']);

const ENTITIES = {
    '&amp;': '&',
    '&lt;': '<',
    '&gt;': '>',
    '&quot;': '"',
    '&apos;': "'",
};

/**
 * @typedef {{ loc: string, lastmod: string | null }} SitemapEntry
 * @typedef {{
 *   verdict?: string,
 *   coverageState?: string,
 *   lastCrawlTime?: string,
 *   googleCanonical?: string,
 *   userCanonical?: string,
 *   indexingState?: string,
 *   robotsTxtState?: string,
 *   pageFetchState?: string,
 * }} IndexStatus
 * @typedef {{ state: 'healthy' | 'waiting' | 'request' | 'problem', reason: string, crawledOn?: string | null }} Finding
 * @typedef {{ id: string, version: number, data: Record<string, unknown> }} Row
 */

/**
 * @param {string} xml
 * @returns {SitemapEntry[]}
 */
export function parseSitemap(xml) {
    const read = (block, tag) =>
        block
            .match(new RegExp(`<${tag}>\\s*([^<]+?)\\s*</${tag}>`))?.[1]
            .replace(/&(?:amp|lt|gt|quot|apos);/g, (entity) => ENTITIES[entity]) ??
        null;

    const entries = [...xml.matchAll(/<url>([\s\S]*?)<\/url>/g)]
        .map(([, block]) => ({
            loc: read(block, 'loc'),
            lastmod: read(block, 'lastmod'),
        }));

    if (entries.length === 0) {
        throw new Error('The sitemap lists no URLs.');
    }

    // One spelling per page and whole days, so every later comparison agrees.
    const pages = new Map();

    for (const { loc, lastmod } of entries) {
        if (loc === null || !URL.canParse(loc)) {
            throw new Error('The sitemap lists an address that is not a URL.');
        }

        const { href } = new URL(loc);
        const day = lastmod?.slice(0, 10) ?? null;

        if (day !== null && !isCalendarDay(day)) {
            throw new Error('The sitemap lists a lastmod that is not a date.');
        }

        const known = pages.get(href)?.lastmod ?? null;

        pages.set(href, { loc: href, lastmod: (day ?? '') > (known ?? '') ? day : known });
    }

    return [...pages.values()];
}

/** @param {string} day */
function isCalendarDay(day) {
    const time = Date.parse(`${day}T00:00:00Z`);

    return !Number.isNaN(time) && new Date(time).toISOString().startsWith(day);
}

/** Whether two addresses differ by more than spelling, such as a bare host's slash. */
function isOtherPage(canonical, loc) {
    return (
        Boolean(canonical) &&
        (URL.canParse(canonical) ? new URL(canonical).href : canonical) !== new URL(loc).href
    );
}

/**
 * Submit when Google has never seen this sitemap, holds a different number of
 * URLs, or a page changed on or after the day it was last submitted.
 *
 * @param {SitemapEntry[]} entries
 * @param {{ lastSubmitted?: string, contents?: Array<{ submitted?: string | number }> } | null} known
 */
export function shouldSubmitSitemap(entries, known) {
    if (!known?.lastSubmitted) {
        return true;
    }

    const submitted = (known.contents ?? []).reduce(
        (total, content) => total + Number(content.submitted ?? 0),
        0,
    );
    const submittedOn = known.lastSubmitted.slice(0, 10);

    return (
        submitted !== entries.length ||
        entries.some(({ lastmod }) => lastmod !== null && lastmod.slice(0, 10) >= submittedOn)
    );
}

/**
 * What Google's last crawl found wrong with the page itself, if anything.
 *
 * @param {SitemapEntry} entry
 * @param {IndexStatus} status
 */
function pageProblem(entry, status) {
    if (status.indexingState?.startsWith('BLOCKED')) {
        return `Google sees a noindex rule (${status.indexingState}).`;
    }

    if (status.pageFetchState && !FETCHABLE.has(status.pageFetchState)) {
        return `Google could not fetch the page (${status.pageFetchState}).`;
    }

    if (isOtherPage(status.googleCanonical, entry.loc)) {
        return `Google chose another canonical: ${status.googleCanonical}`;
    }

    if (isOtherPage(status.userCanonical, entry.loc)) {
        return `The page declares another canonical: ${status.userCanonical}`;
    }

    return null;
}

/**
 * @param {SitemapEntry} entry
 * @param {IndexStatus} status
 * @param {Date} now
 * @returns {Finding}
 */
export function classify(entry, status, now) {
    // Google cannot crawl past robots.txt, so this one holds whatever the dates say.
    if (status.robotsTxtState === 'DISALLOWED') {
        return {
            state: 'problem',
            reason: 'robots.txt blocks this page.',
            crawledOn: now.toISOString().slice(0, 10),
        };
    }

    const crawledOn = status.lastCrawlTime?.slice(0, 10) ?? null;
    const changedOn = entry.lastmod?.slice(0, 10) ?? null;
    const cause = pageProblem(entry, status);

    // Asking Google to crawl again fixes none of these, unless the page changed
    // after the crawl that found them: then they describe a version that is gone.
    if (cause && !(crawledOn && changedOn && crawledOn < changedOn)) {
        return { state: 'problem', reason: cause, crawledOn };
    }

    const isIndexed = status.verdict === 'PASS';
    const isStale = changedOn !== null && (crawledOn === null || crawledOn < changedOn);

    if (isIndexed && !isStale) {
        return { state: 'healthy', reason: 'Indexed, and crawled since it last changed.' };
    }

    // Only posts carry a date. An unindexed page without one is queued at once:
    // there is no change to wait out, and one early request is harmless.
    if (changedOn !== null && now.getTime() - Date.parse(changedOn) < GRACE_DAYS * DAY_MS) {
        return { state: 'waiting', reason: `Changed ${changedOn}; still inside the ${GRACE_DAYS}-day wait.` };
    }

    return {
        state: 'request',
        reason: isIndexed
            ? `Indexed, but last crawled ${crawledOn ?? 'never'} and changed ${changedOn}.`
            : `Not indexed (${status.coverageState ?? 'unknown'}); last crawled ${crawledOn ?? 'never'}.`,
    };
}

/**
 * Readable, plus a hash so two addresses that slugify alike keep separate rows.
 *
 * @param {string} loc
 */
export function rowId(loc) {
    const path = new URL(loc).pathname
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-|-$/g, '');

    const hash = createHash('sha256').update(loc).digest('hex').slice(0, 8);

    return `idx-${(path || 'home').slice(0, 100)}-${hash}`;
}

/**
 * The write a page needs, or null when its row is already right.
 *
 * `in_progress` means someone clicked Request indexing. Asking again does not
 * make Google faster, so that row stays put until the page recovers or the crawl
 * that follows finds a problem. A row a person closed stays closed. Otherwise
 * only a newer `lastmod` reopens either, because that is a version nobody has
 * asked Google about. Rows the watcher did not
 * create are never touched.
 *
 * @param {SitemapEntry} entry
 * @param {Finding} finding
 * @param {Row | undefined} row
 * @param {Date} now
 * @returns {{ type: 'create' | 'update', id: string, version: number, data: Record<string, unknown> } | null}
 */
export function planWrite(entry, finding, row, now) {
    const id = rowId(entry.loc);
    const today = now.toISOString().slice(0, 10);

    if (finding.state === 'waiting' || (row && row.data.added_by !== OWNER)) {
        return null;
    }

    if (finding.state === 'healthy') {
        // Also recorded on a row a person closed: their decision covered the
        // failure they saw, not one that comes after the page recovered.
        return row && (row.data.status !== 'done' || row.data.closed_by !== OWNER)
            ? close(row, finding.reason, today)
            : null;
    }

    const isRequest = finding.state === 'request';
    const category = isRequest ? 'Indexing queue' : 'Indexing problem';
    const data = {
        added_by: OWNER,
        kind: 'action',
        category,
        priority: 'Medium',
        status: 'open',
        title: `${isRequest ? 'Request indexing' : 'Fix indexing'}: ${new URL(entry.loc).pathname}`,
        target_urls: entry.loc,
        page_lastmod: entry.lastmod,
        // Request reasons carry dates that move, so only a problem has a cause.
        cause: isRequest ? null : finding.reason,
        evidence: `${finding.reason} Checked ${today}.`,
        rationale: isRequest
            ? 'In Search Console, inspect this URL and click Request indexing once. Then set status to in_progress and requested_on to the date. Do not repeat it: repeat requests do not speed Google up.'
            : 'A recrawl request will not fix this. The page or its settings need a change.',
        closed_by: null,
        requested_on: null,
    };

    if (!row) {
        return { type: 'create', id, version: 0, data };
    }

    // The row can hold an older date than the page: changes are not recorded
    // while they wait. A request made since the change already covers it.
    const requestedOn = String(row.data.requested_on ?? '');
    const isNewVersion =
        entry.lastmod !== null &&
        entry.lastmod > String(row.data.page_lastmod ?? '') &&
        !(/^\d{4}-\d{2}-\d{2}/.test(requestedOn) && requestedOn >= entry.lastmod);
    const isSettledByPerson =
        row.data.status === 'in_progress' ||
        (row.data.status === 'done' && row.data.closed_by !== OWNER);
    // Google came back after the request and found something else wrong. That is
    // the answer the person was waiting for, not a reason to keep waiting.
    const isAnswered =
        finding.state === 'problem' &&
        row.data.status === 'in_progress' &&
        row.data.category !== category &&
        /^\d{4}-\d{2}-\d{2}/.test(requestedOn) &&
        (finding.crawledOn ?? '') >= requestedOn.slice(0, 10);
    const needsUpdate =
        isNewVersion ||
        isAnswered ||
        (!isSettledByPerson &&
            (row.data.status === 'done' ||
                row.data.category !== category ||
                (row.data.cause ?? null) !== data.cause));

    return needsUpdate ? { type: 'update', id, version: row.version, data } : null;
}

/**
 * Close rows for pages that left the sitemap.
 *
 * @param {Row[]} rows
 * @param {SitemapEntry[]} entries
 * @param {Date} now
 */
export function planRetired(rows, entries, now) {
    const live = new Set(entries.map((entry) => rowId(entry.loc)));
    const today = now.toISOString().slice(0, 10);

    return rows
        .filter((row) => row.data.added_by === OWNER && row.data.status !== 'done' && !live.has(row.id))
        .map((row) => close(row, 'The page is no longer in the sitemap.', today));
}

/**
 * @param {Row} row
 * @param {string} reason
 * @param {string} today
 */
function close(row, reason, today) {
    return {
        type: /** @type {const} */ ('update'),
        id: row.id,
        version: row.version,
        data: { status: 'done', closed_by: OWNER, evidence: `${reason} Checked ${today}.` },
    };
}
