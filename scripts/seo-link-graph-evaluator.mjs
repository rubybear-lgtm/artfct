export const DEFAULT_THRESHOLDS = Object.freeze({
    minSitemapInlinks: 1,
    minBlogInlinks: 5,
    minDocsOutlinks: 15,
});

export const DEFAULT_CANONICAL_ORIGINS = Object.freeze([
    'https://artfct.dev',
    'http://artfct.dev',
]);

const SKIPPED_PROTOCOLS = new Set([
    'mailto:',
    'tel:',
    'javascript:',
    'data:',
    'blob:',
    'cursor:',
    'vscode:',
]);

/**
 * Normalize a pathname for link-graph matching: always leading slash,
 * no trailing slash except for root `/`.
 *
 * @param {string} pathname
 * @returns {string}
 */
export function normalizePath(pathname) {
    const trimmed = pathname.trim();

    if (trimmed === '' || trimmed === '/') {
        return '/';
    }

    const withLeading = trimmed.startsWith('/') ? trimmed : `/${trimmed}`;

    return withLeading.replace(/\/+$/, '') || '/';
}

/**
 * Hosted artifact viewer routes (`/a/*`) resolve against Cloudflare D1/R2
 * rather than local test SQLite, so they cannot be status-checked in an
 * isolated local/CI app boot without the Worker + R2 stack.
 *
 * @param {string} pathname
 * @returns {boolean}
 */
export function shouldSkipStatusCheck(pathname) {
    const normalized = normalizePath(pathname);

    return normalized === '/a' || normalized.startsWith('/a/');
}

/**
 * Resolve a raw `<a href>` attribute from a page into an internal target, or
 * return `null` for empty, hash-only, non-HTTP(S), or external links.
 *
 * @param {string | null | undefined} rawHref
 * @param {string} sourcePath
 * @param {string} origin
 * @param {readonly string[]} [canonicalOrigins]
 * @returns {{ path: string, checkTarget: string, isSelf: boolean } | null}
 */
export function resolveInternalLink(
    rawHref,
    sourcePath,
    origin,
    canonicalOrigins = DEFAULT_CANONICAL_ORIGINS,
) {
    if (typeof rawHref !== 'string') {
        return null;
    }

    const trimmed = rawHref.trim();

    if (trimmed === '' || trimmed.startsWith('#')) {
        return null;
    }

    const lower = trimmed.toLowerCase();

    for (const protocol of SKIPPED_PROTOCOLS) {
        if (lower.startsWith(protocol)) {
            return null;
        }
    }

    let parsed;

    try {
        parsed = new URL(trimmed, new URL(sourcePath, origin));
    } catch {
        return null;
    }

    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
        return null;
    }

    const allowedOrigins = new Set([origin, ...canonicalOrigins]);

    if (!allowedOrigins.has(parsed.origin)) {
        return null;
    }

    const normalizedSource = normalizePath(sourcePath);
    const normalizedTarget = normalizePath(parsed.pathname);
    const checkTarget = `${parsed.pathname || '/'}${parsed.search}`;

    return {
        path: normalizedTarget,
        checkTarget,
        isSelf: normalizedTarget === normalizedSource,
    };
}

/**
 * Collect every unique non-skipped internal `<main>` link target that requires
 * an HTTP status check (excluding pages already crawled via the sitemap).
 *
 * @param {Array<{ path: string, mainHrefs: string[] }>} pages
 * @param {string} origin
 * @param {readonly string[]} [canonicalOrigins]
 * @returns {string[]}
 */
export function collectInternalCheckTargets(
    pages,
    origin,
    canonicalOrigins = DEFAULT_CANONICAL_ORIGINS,
) {
    const targets = new Set();

    for (const page of pages) {
        for (const href of page.mainHrefs) {
            const resolved = resolveInternalLink(href, page.path, origin, canonicalOrigins);

            if (!resolved || shouldSkipStatusCheck(resolved.path)) {
                continue;
            }

            targets.add(resolved.checkTarget);
        }
    }

    return [...targets].sort();
}

/**
 * Evaluate all rendered-DOM SEO & link-graph invariants across crawled sitemap pages.
 *
 * @param {{
 *   sitemapPaths: string[],
 *   publishedBlogPaths: string[],
 *   guideIds: string[],
 *   pages: Array<{
 *     path: string,
 *     status: number,
 *     hasMain: boolean,
 *     mainHrefs: string[],
 *     consoleErrors: string[],
 *     pageErrors: string[],
 *   }>,
 *   statusByTarget: Record<string, number>,
 *   origin: string,
 *   canonicalOrigins?: readonly string[],
 *   thresholds?: Partial<typeof DEFAULT_THRESHOLDS>,
 * }} input
 */
export function evaluateLinkGraph({
    sitemapPaths,
    publishedBlogPaths,
    guideIds,
    pages,
    statusByTarget,
    origin,
    canonicalOrigins = DEFAULT_CANONICAL_ORIGINS,
    thresholds = {},
}) {
    const limits = { ...DEFAULT_THRESHOLDS, ...thresholds };
    const normalizedSitemap = sitemapPaths.map(normalizePath);
    const sitemapSet = new Set(normalizedSitemap);
    const normalizedBlogPaths = publishedBlogPaths.map(normalizePath);
    const violations = [];

    if (normalizedSitemap.length === 0) {
        violations.push('sitemap.xml returned 0 URLs.');
    }

    if (normalizedBlogPaths.length === 0) {
        violations.push('BlogContent::all() returned 0 published blog posts.');
    }

    if (guideIds.length === 0) {
        violations.push('AiToolSetup::guides() returned 0 guides.');
    }

    /** @type {Map<string, Set<string>>} */
    const inlinksByTarget = new Map();

    /** @type {Map<string, Set<string>>} */
    const sitemapOutlinksBySource = new Map();

    /** @type {Map<string, Set<string>>} */
    const allOutlinksBySource = new Map();

    /** @type {Map<string, Set<string>>} */
    const sourcesByCheckTarget = new Map();

    for (const path of normalizedSitemap) {
        inlinksByTarget.set(path, new Set());
        sitemapOutlinksBySource.set(path, new Set());
        allOutlinksBySource.set(path, new Set());
    }

    const pagesByPath = new Map();

    for (const page of pages) {
        const sourcePath = normalizePath(page.path);
        pagesByPath.set(sourcePath, page);

        if (page.status !== 200) {
            violations.push(`Sitemap page ${sourcePath} returned HTTP ${page.status} (expected 200).`);
        }

        if (!page.hasMain) {
            violations.push(`Sitemap page ${sourcePath} did not render a <main> landmark.`);
        }

        for (const err of page.consoleErrors) {
            violations.push(`Console error on ${sourcePath}: ${err}`);
        }

        for (const err of page.pageErrors) {
            violations.push(`Uncaught page error on ${sourcePath}: ${err}`);
        }

        for (const rawHref of page.mainHrefs) {
            const resolved = resolveInternalLink(rawHref, sourcePath, origin, canonicalOrigins);

            if (!resolved) {
                continue;
            }

            if (!shouldSkipStatusCheck(resolved.path)) {
                if (!sourcesByCheckTarget.has(resolved.checkTarget)) {
                    sourcesByCheckTarget.set(resolved.checkTarget, new Set());
                }

                sourcesByCheckTarget.get(resolved.checkTarget).add(sourcePath);
            }

            if (resolved.isSelf) {
                continue;
            }

            if (!allOutlinksBySource.has(sourcePath)) {
                allOutlinksBySource.set(sourcePath, new Set());
            }

            allOutlinksBySource.get(sourcePath).add(resolved.path);

            if (sitemapSet.has(resolved.path)) {
                if (!inlinksByTarget.has(resolved.path)) {
                    inlinksByTarget.set(resolved.path, new Set());
                }

                inlinksByTarget.get(resolved.path).add(sourcePath);

                if (!sitemapOutlinksBySource.has(sourcePath)) {
                    sitemapOutlinksBySource.set(sourcePath, new Set());
                }

                sitemapOutlinksBySource.get(sourcePath).add(resolved.path);
            }
        }
    }

    for (const path of normalizedSitemap) {
        if (!pagesByPath.has(path)) {
            violations.push(`Sitemap page ${path} was not crawled.`);
        }
    }

    // 1. 0 editorial orphans: every sitemap URL has >= 1 <main> internal inlink.
    const orphans = [];

    for (const path of normalizedSitemap) {
        const count = inlinksByTarget.get(path)?.size ?? 0;

        if (count < limits.minSitemapInlinks) {
            orphans.push(path);
            violations.push(
                `Editorial orphan: ${path} has ${count} <main> editorial inlinks (minimum ${limits.minSitemapInlinks}).`,
            );
        }
    }

    // 2. Blog inlink floor: every published /blog/* post has >= 5 <main> editorial inlinks.
    const blogInlinkCounts = {};

    for (const blogPath of normalizedBlogPaths) {
        if (!sitemapSet.has(blogPath)) {
            violations.push(`Published blog post ${blogPath} is missing from /sitemap.xml.`);
        }

        const count = inlinksByTarget.get(blogPath)?.size ?? 0;
        blogInlinkCounts[blogPath] = count;

        if (count < limits.minBlogInlinks) {
            violations.push(
                `Blog inlink floor violated: ${blogPath} has ${count} <main> editorial inlinks (minimum ${limits.minBlogInlinks}).`,
            );
        }
    }

    // 3. /docs hub floor: /docs has >= 15 <main> editorial outlinks to sitemap URLs.
    const docsOutlinksCount = sitemapOutlinksBySource.get('/docs')?.size ?? 0;

    if (docsOutlinksCount < limits.minDocsOutlinks) {
        violations.push(
            `/docs hub floor violated: /docs has ${docsOutlinksCount} <main> editorial outlinks to sitemap URLs (minimum ${limits.minDocsOutlinks}).`,
        );
    }

    // 4. /connect crawlability: /connect <main> links every AiToolSetup guide.
    const connectOutlinks = allOutlinksBySource.get('/connect') ?? new Set();
    const missingConnectGuides = [];

    for (const guideId of guideIds) {
        const expectedPath = normalizePath(`/connect/${guideId}`);

        if (!connectOutlinks.has(expectedPath)) {
            missingConnectGuides.push(expectedPath);
            violations.push(`/connect <main> is missing a crawlable link to ${expectedPath}.`);
        }
    }

    // 5. 0 broken internal <main> links: every checked internal target returns 200 or 301.
    const brokenLinks = [];

    for (const [target, sources] of sourcesByCheckTarget.entries()) {
        const status = statusByTarget[target];

        if (status !== 200 && status !== 301) {
            const sourceList = [...sources].sort().join(', ');
            brokenLinks.push({ target, status: status ?? null, sources: [...sources].sort() });
            violations.push(
                `Broken internal <main> link: ${target} returned HTTP ${status ?? 'UNREACHABLE'} (linked from: ${sourceList}).`,
            );
        }
    }

    return {
        ok: violations.length === 0,
        violations,
        metrics: {
            sitemapCount: normalizedSitemap.length,
            crawledCount: pages.length,
            orphanCount: orphans.length,
            minBlogInlinksObserved:
                normalizedBlogPaths.length > 0
                    ? Math.min(...Object.values(blogInlinkCounts))
                    : 0,
            blogInlinkCounts,
            docsOutlinksCount,
            connectGuidesCount: guideIds.length,
            missingConnectGuides,
            checkedInternalTargetsCount: sourcesByCheckTarget.size,
            brokenLinks,
        },
    };
}
