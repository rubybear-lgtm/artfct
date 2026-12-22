import assert from 'node:assert/strict';
import test from 'node:test';
import {
    collectInternalCheckTargets,
    evaluateLinkGraph,
    normalizePath,
    resolveInternalLink,
    shouldSkipStatusCheck,
} from './seo-link-graph-evaluator.mjs';

const ORIGIN = 'http://127.0.0.1:41234';

function buildHealthyFixture() {
    const blogPaths = [
        '/blog/post-one',
        '/blog/post-two',
        '/blog/post-three',
        '/blog/post-four',
        '/blog/post-five',
    ];
    const guideIds = ['connect-claude-code', 'connect-codex', 'connect-cursor'];
    const connectPaths = guideIds.map((id) => `/connect/${id}`);
    const extraHubTargets = [
        '/',
        '/blog',
        '/connect',
        '/terms',
        '/privacy',
        '/support',
        '/docs-extra-1',
        '/docs-extra-2',
    ];

    const sitemapPaths = [
        '/',
        '/docs',
        '/blog',
        '/connect',
        '/terms',
        '/privacy',
        '/support',
        ...blogPaths,
        ...connectPaths,
        '/docs-extra-1',
        '/docs-extra-2',
    ];

    const pages = [
        {
            path: '/',
            status: 200,
            hasMain: true,
            mainHrefs: [
                '/docs',
                '/blog',
                '/connect',
                '/terms',
                '/privacy',
                '/support',
                ...blogPaths,
                ...connectPaths,
                '/docs-extra-1',
                '/docs-extra-2',
                // Hosted artifact link: explicitly skipped from local HTTP status checks.
                '/a/abc123def4567',
                // Hash-only & external links: ignored by internal link-graph checks.
                '#plans',
                'https://github.com/artfct-dev',
                'mailto:hello@artfct.dev',
            ],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/docs',
            status: 200,
            hasMain: true,
            mainHrefs: [
                ...extraHubTargets,
                ...blogPaths,
                ...connectPaths,
                // Self-link & hash self-link must not inflate /docs outlinks.
                '/docs',
                '/docs#mcp',
            ],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/blog',
            status: 200,
            hasMain: true,
            mainHrefs: ['/', '/docs', ...blogPaths],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/connect',
            status: 200,
            hasMain: true,
            mainHrefs: ['/', '/docs', ...connectPaths, ...blogPaths],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/terms',
            status: 200,
            hasMain: true,
            mainHrefs: ['/privacy', '/support'],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/privacy',
            status: 200,
            hasMain: true,
            mainHrefs: ['/terms', '/support'],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/support',
            status: 200,
            hasMain: true,
            mainHrefs: ['/docs', '/connect'],
            consoleErrors: [],
            pageErrors: [],
        },
        ...blogPaths.map((blogPath) => ({
            path: blogPath,
            status: 200,
            hasMain: true,
            mainHrefs: [
                ...blogPaths.filter((other) => other !== blogPath),
                '/docs',
                '/connect',
                '/pricing', // Retired 301 redirect is allowed.
            ],
            consoleErrors: [],
            pageErrors: [],
        })),
        ...connectPaths.map((connectPath) => ({
            path: connectPath,
            status: 200,
            hasMain: true,
            mainHrefs: ['/connect', '/docs', ...blogPaths],
            consoleErrors: [],
            pageErrors: [],
        })),
        {
            path: '/docs-extra-1',
            status: 200,
            hasMain: true,
            mainHrefs: ['/docs'],
            consoleErrors: [],
            pageErrors: [],
        },
        {
            path: '/docs-extra-2',
            status: 200,
            hasMain: true,
            mainHrefs: ['/docs'],
            consoleErrors: [],
            pageErrors: [],
        },
    ];

    /** @type {Record<string, number>} */
    const statusByTarget = {
        '/pricing': 301,
    };

    for (const path of sitemapPaths) {
        statusByTarget[path] = 200;
    }

    return {
        sitemapPaths,
        publishedBlogPaths: blogPaths,
        guideIds,
        pages,
        statusByTarget,
        origin: ORIGIN,
    };
}

test('normalizes internal links, excludes self/hash/external links, and skips /a/* status checks', () => {
    assert.equal(normalizePath('/'), '/');
    assert.equal(normalizePath('/docs/'), '/docs');
    assert.equal(shouldSkipStatusCheck('/a/abc123def4567'), true);
    assert.equal(shouldSkipStatusCheck('/a/abc123def4567/v/2'), true);
    assert.equal(shouldSkipStatusCheck('/artfct-pstack'), false);

    assert.equal(resolveInternalLink('#section', '/docs', ORIGIN), null);
    assert.equal(resolveInternalLink('mailto:test@example.com', '/docs', ORIGIN), null);
    assert.equal(resolveInternalLink('https://example.com/foo', '/docs', ORIGIN), null);

    const canonical = resolveInternalLink(
        'https://artfct.dev/blog/post-one/#faq',
        '/docs',
        ORIGIN,
    );
    assert.deepEqual(canonical, {
        path: '/blog/post-one',
        checkTarget: '/blog/post-one/',
        isSelf: false,
    });

    const selfLink = resolveInternalLink('/docs#mcp', '/docs', ORIGIN);
    assert.deepEqual(selfLink, {
        path: '/docs',
        checkTarget: '/docs',
        isSelf: true,
    });
});

test('passes on a healthy link graph and excludes /a/* from HTTP check targets', () => {
    const fixture = buildHealthyFixture();
    const targets = collectInternalCheckTargets(fixture.pages, ORIGIN);

    assert.ok(!targets.includes('/a/abc123def4567'));
    assert.ok(targets.includes('/pricing'));

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, true, `Unexpected violations: ${report.violations.join('; ')}`);
    assert.equal(report.metrics.orphanCount, 0);
    assert.ok(report.metrics.minBlogInlinksObserved >= 5);
    assert.ok(report.metrics.docsOutlinksCount >= 15);
    assert.equal(report.metrics.brokenLinks.length, 0);
});

test('fails when a sitemap URL becomes an editorial orphan (0 <main> inlinks)', () => {
    const fixture = buildHealthyFixture();
    fixture.sitemapPaths.push('/orphan-page');
    fixture.pages.push({
        path: '/orphan-page',
        status: 200,
        hasMain: true,
        mainHrefs: ['/orphan-page', '#top'], // Self-link and hash must not save it.
        consoleErrors: [],
        pageErrors: [],
    });
    fixture.statusByTarget['/orphan-page'] = 200;

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.ok(
        report.violations.some((msg) => msg.includes('Editorial orphan: /orphan-page')),
        `Expected orphan violation, got: ${report.violations.join('; ')}`,
    );
});

test('fails when a published blog post drops below the 5 <main> editorial inlink floor', () => {
    const fixture = buildHealthyFixture();
    const target = '/blog/post-one';

    // Remove links to /blog/post-one from all pages except 4 sources.
    let kept = 0;

    for (const page of fixture.pages) {
        if (page.path === target) {
            continue;
        }

        if (page.mainHrefs.includes(target)) {
            if (kept < 4) {
                kept += 1;
            } else {
                page.mainHrefs = page.mainHrefs.filter((href) => href !== target);
            }
        }
    }

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.equal(report.metrics.blogInlinkCounts[target], 4);
    assert.ok(
        report.violations.some((msg) =>
            msg.includes(`Blog inlink floor violated: ${target} has 4`),
        ),
    );
});

test('fails when /docs drops below the 15 <main> editorial outlink floor', () => {
    const fixture = buildHealthyFixture();
    const docsPage = fixture.pages.find((page) => page.path === '/docs');
    docsPage.mainHrefs = docsPage.mainHrefs.slice(0, 10);

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.ok(
        report.violations.some((msg) => msg.includes('/docs hub floor violated')),
    );
});

test('fails when /connect <main> omits a guide from AiToolSetup::guides()', () => {
    const fixture = buildHealthyFixture();
    const connectPage = fixture.pages.find((page) => page.path === '/connect');
    connectPage.mainHrefs = connectPage.mainHrefs.filter(
        (href) => href !== '/connect/connect-cursor',
    );

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.ok(
        report.violations.some((msg) =>
            msg.includes('/connect <main> is missing a crawlable link to /connect/connect-cursor'),
        ),
    );
});

test('fails on a broken internal <main> link (HTTP 404)', () => {
    const fixture = buildHealthyFixture();
    const docsPage = fixture.pages.find((page) => page.path === '/docs');
    docsPage.mainHrefs.push('/does-not-exist');
    fixture.statusByTarget['/does-not-exist'] = 404;

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.ok(
        report.violations.some((msg) =>
            msg.includes('Broken internal <main> link: /does-not-exist returned HTTP 404'),
        ),
    );
});

test('fails on console errors or uncaught page errors', () => {
    const fixture = buildHealthyFixture();
    fixture.pages[0].consoleErrors.push('TypeError: boom');
    fixture.pages[1].pageErrors.push('ReferenceError: missing');

    const report = evaluateLinkGraph(fixture);
    assert.equal(report.ok, false);
    assert.ok(report.violations.some((msg) => msg.includes('Console error on /')));
    assert.ok(report.violations.some((msg) => msg.includes('Uncaught page error on /docs')));
});
