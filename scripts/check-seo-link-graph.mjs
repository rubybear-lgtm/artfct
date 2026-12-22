#!/usr/bin/env node
/**
 * Rendered-DOM sitewide SEO & link-graph invariant checker.
 *
 * Boots a local PHP server (unless --base-url is supplied), crawls every URL
 * in /sitemap.xml in real headless Chromium via Playwright, and enforces:
 *   - 0 editorial orphans across all sitemap URLs (>= 1 <main> inlink)
 *   - >= 5 <main> editorial inlinks to every published /blog/* post
 *   - >= 15 <main> editorial outlinks from /docs to sitemap URLs
 *   - /connect <main> links every AiToolSetup::guides() page
 *   - 0 broken internal <main> links (HTTP 200 or 301; /a/* skipped)
 *   - 0 console errors and 0 uncaught page errors
 */

import { execFileSync, spawn } from 'node:child_process';
import { createServer } from 'node:net';
import { chromium } from 'playwright';
import {
    collectInternalCheckTargets,
    evaluateLinkGraph,
    normalizePath,
} from './seo-link-graph-evaluator.mjs';

const CONCURRENCY = 4;
const SERVER_BOOT_TIMEOUT_MS = 20_000;
const PAGE_TIMEOUT_MS = 20_000;

function parseArgs(argv) {
    let baseUrl = null;

    for (let i = 0; i < argv.length; i += 1) {
        if (argv[i] === '--base-url' && argv[i + 1]) {
            baseUrl = argv[i + 1].replace(/\/+$/, '');
            i += 1;
        }
    }

    return { baseUrl };
}

function findFreePort() {
    return new Promise((resolve, reject) => {
        const server = createServer();
        server.unref();
        server.on('error', reject);
        server.listen(0, '127.0.0.1', () => {
            const address = server.address();

            if (!address || typeof address === 'string') {
                server.close();
                reject(new Error('Could not determine ephemeral TCP port.'));

                return;
            }

            const { port } = address;
            server.close(() => resolve(port));
        });
    });
}

function loadAppSeoCatalog() {
    const phpScript = [
        'require "vendor/autoload.php";',
        '$app = require "bootstrap/app.php";',
        '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();',
        '$blogSlugs = array_map(fn ($post) => $post->slug, app(App\\Services\\Blog\\BlogContent::class)->all());',
        '$guideIds = array_map(fn ($guide) => $guide["id"], App\\Support\\AiToolSetup::forCurrentEnvironment()->guides());',
        'echo json_encode(["blogSlugs" => $blogSlugs, "guideIds" => $guideIds], JSON_THROW_ON_ERROR);',
    ].join(' ');

    const raw = execFileSync('php', ['-r', phpScript], {
        encoding: 'utf8',
        env: {
            ...process.env,
            APP_ENV: 'testing',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: ':memory:',
            SESSION_DRIVER: 'array',
            CACHE_STORE: 'array',
        },
    });

    return JSON.parse(raw);
}

function sendSignalToChild(child, signal) {
    if (child.exitCode !== null || child.signalCode !== null) {
        return;
    }

    if (process.platform !== 'win32' && typeof child.pid === 'number') {
        try {
            process.kill(-child.pid, signal);

            return;
        } catch {
            // Process group already exited or unavailable; fall back to direct child kill.
        }
    }

    try {
        child.kill(signal);
    } catch {
        // Already exited.
    }
}

function createServerStopper(child) {
    let stopPromise = null;

    return () => {
        if (stopPromise) {
            return stopPromise;
        }

        stopPromise = (async () => {
            if (child.exitCode !== null || child.signalCode !== null) {
                return;
            }

            const closed = new Promise((resolve) => {
                child.once('close', resolve);
            });

            sendSignalToChild(child, 'SIGTERM');
            await Promise.race([
                closed,
                new Promise((resolve) => setTimeout(resolve, 3_000)),
            ]);

            if (child.exitCode === null && child.signalCode === null) {
                sendSignalToChild(child, 'SIGKILL');
                await Promise.race([
                    closed,
                    new Promise((resolve) => setTimeout(resolve, 1_000)),
                ]);
            }
        })();

        return stopPromise;
    };
}

async function waitForServer(baseUrl, child, isAborted) {
    const deadline = Date.now() + SERVER_BOOT_TIMEOUT_MS;

    while (Date.now() < deadline) {
        if (isAborted()) {
            throw new Error('Server startup aborted by signal.');
        }

        if (child.exitCode !== null || child.signalCode !== null) {
            throw new Error(
                `Local Laravel server exited early (code=${child.exitCode}, signal=${child.signalCode}).`,
            );
        }

        try {
            const response = await fetch(`${baseUrl}/sitemap.xml`, {
                redirect: 'manual',
            });

            if (response.status === 200) {
                return;
            }
        } catch {
            // Server is still booting.
        }

        await new Promise((resolve) => setTimeout(resolve, 150));
    }

    throw new Error(`Timed out waiting for local Laravel server at ${baseUrl}`);
}

async function startLocalServer({ onStopReady, isAborted }) {
    const port = await findFreePort();
    const baseUrl = `http://127.0.0.1:${port}`;
    const stderrChunks = [];

    const child = spawn(
        'php',
        ['artisan', 'serve', '--host=127.0.0.1', `--port=${port}`, '--no-reload'],
        {
            detached: process.platform !== 'win32',
            env: {
                ...process.env,
                APP_ENV: 'testing',
                APP_URL: baseUrl,
                DB_CONNECTION: 'sqlite',
                DB_DATABASE: ':memory:',
                SESSION_DRIVER: 'array',
                CACHE_STORE: 'array',
                AUTHKIT_DEV_LOGIN_ENABLED: 'true',
                POSTHOG_ENABLED: 'false',
                PHP_CLI_SERVER_WORKERS: '4',
            },
            stdio: ['ignore', 'ignore', 'pipe'],
        },
    );

    const stop = createServerStopper(child);
    onStopReady(stop);

    child.stderr.on('data', (chunk) => {
        if (stderrChunks.length < 200) {
            stderrChunks.push(chunk.toString());
        }
    });

    try {
        await waitForServer(baseUrl, child, isAborted);
    } catch (error) {
        await stop();

        const details = stderrChunks.join('').trim();

        throw new Error(
            `${error.message}${details ? `\nServer stderr:\n${details}` : ''}`,
        );
    }

    return { baseUrl, stop };
}

async function fetchSitemapPaths(baseUrl) {
    const response = await fetch(`${baseUrl}/sitemap.xml`, { redirect: 'manual' });

    if (response.status !== 200) {
        throw new Error(`/sitemap.xml returned HTTP ${response.status}`);
    }

    const xml = await response.text();
    const matches = [...xml.matchAll(/<loc>(.*?)<\/loc>/g)];

    return matches.map((match) => {
        const parsed = new URL(match[1].trim(), baseUrl);

        return normalizePath(parsed.pathname);
    });
}

async function crawlPages(browser, baseUrl, origin, sitemapPaths) {
    const queue = [...sitemapPaths];
    const results = [];
    const context = await browser.newContext();

    // Keep crawling fast and deterministic: never let external beacons/fonts hang a page,
    // and share one browser context so compiled Vite bundles are cached across pages.
    await context.route('**/*', (route) => {
        const url = route.request().url();

        if (url.startsWith('data:') || url.startsWith('blob:')) {
            return route.continue();
        }

        try {
            if (new URL(url).origin === origin) {
                return route.continue();
            }
        } catch {
            // Abort malformed URLs.
        }

        return route.abort();
    });

    async function worker() {
        const page = await context.newPage();

        try {
            while (queue.length > 0) {
                const path = queue.shift();

                if (!path) {
                    break;
                }

                const consoleErrors = [];
                const pageErrors = [];

                const onConsole = (message) => {
                    if (message.type() === 'error') {
                        consoleErrors.push(message.text());
                    }
                };

                const onPageError = (error) => {
                    pageErrors.push(error.message || String(error));
                };

                page.on('console', onConsole);
                page.on('pageerror', onPageError);

                try {
                    const response = await page.goto(`${baseUrl}${path}`, {
                        waitUntil: 'domcontentloaded',
                        timeout: PAGE_TIMEOUT_MS,
                    });

                    let hasMain = false;

                    try {
                        await page.waitForSelector('#app main', { timeout: PAGE_TIMEOUT_MS });
                        hasMain = true;
                    } catch {
                        hasMain = false;
                    }

                    const mainHrefs = hasMain
                        ? await page.evaluate(() =>
                              Array.from(document.querySelectorAll('#app main a[href]'))
                                  .map((anchor) => anchor.getAttribute('href') || '')
                                  .filter((href) => href.length > 0),
                          )
                        : [];

                    results.push({
                        path,
                        status: response ? response.status() : 0,
                        hasMain,
                        mainHrefs,
                        consoleErrors,
                        pageErrors,
                    });
                } finally {
                    page.off('console', onConsole);
                    page.off('pageerror', onPageError);
                }
            }
        } finally {
            await page.close();
        }
    }

    try {
        const workers = Array.from(
            { length: Math.min(CONCURRENCY, Math.max(1, sitemapPaths.length)) },
            () => worker(),
        );

        await Promise.all(workers);
    } finally {
        await context.close();
    }

    return results;
}

async function checkTargetStatuses(baseUrl, targets, crawledPages) {
    /** @type {Record<string, number>} */
    const statusByTarget = {};

    for (const page of crawledPages) {
        statusByTarget[page.path] = page.status;
    }

    const unchecked = targets.filter((target) => statusByTarget[target] === undefined);
    const queue = [...unchecked];

    async function worker() {
        while (queue.length > 0) {
            const target = queue.shift();

            if (!target) {
                break;
            }

            try {
                const response = await fetch(`${baseUrl}${target}`, {
                    redirect: 'manual',
                });
                statusByTarget[target] = response.status;
            } catch {
                statusByTarget[target] = 0;
            }
        }
    }

    const workers = Array.from(
        { length: Math.min(CONCURRENCY, Math.max(1, unchecked.length)) },
        () => worker(),
    );

    await Promise.all(workers);

    return statusByTarget;
}

async function main() {
    const startedAt = Date.now();
    const { baseUrl: suppliedBaseUrl } = parseArgs(process.argv.slice(2));
    const catalog = loadAppSeoCatalog();
    const publishedBlogPaths = catalog.blogSlugs.map((slug) => `/blog/${slug}`);
    const guideIds = catalog.guideIds;

    let stopServer = null;
    let browser = null;
    let aborted = false;
    let shuttingDown = false;

    const cleanup = async () => {
        if (browser) {
            const currentBrowser = browser;
            browser = null;

            try {
                await currentBrowser.close();
            } catch {
                // Browser already closed or closing during signal teardown.
            }
        }

        if (stopServer) {
            const currentStop = stopServer;
            stopServer = null;
            await currentStop();
        }
    };

    const handleSignal = (signal) => {
        if (shuttingDown) {
            return;
        }

        shuttingDown = true;
        aborted = true;

        const exitCode = signal === 'SIGINT' ? 130 : 143;

        cleanup().finally(() => {
            process.exit(exitCode);
        });
    };

    const onSigint = () => handleSignal('SIGINT');
    const onSigterm = () => handleSignal('SIGTERM');

    process.on('SIGINT', onSigint);
    process.on('SIGTERM', onSigterm);

    try {
        const baseUrl =
            suppliedBaseUrl ??
            (
                await startLocalServer({
                    onStopReady: (stop) => {
                        stopServer = stop;
                    },
                    isAborted: () => aborted,
                })
            ).baseUrl;
        const origin = new URL(baseUrl).origin;
        const sitemapPaths = await fetchSitemapPaths(baseUrl);

        browser = await chromium.launch({ headless: true });

        const pages = await crawlPages(browser, baseUrl, origin, sitemapPaths);
        const checkTargets = collectInternalCheckTargets(pages, origin);
        const statusByTarget = await checkTargetStatuses(baseUrl, checkTargets, pages);

        const report = evaluateLinkGraph({
            sitemapPaths,
            publishedBlogPaths,
            guideIds,
            pages,
            statusByTarget,
            origin,
        });

        const elapsedSeconds = ((Date.now() - startedAt) / 1000).toFixed(2);
        const { metrics } = report;

        console.log(
            `SEO link-graph crawl: ${metrics.crawledCount}/${metrics.sitemapCount} sitemap pages crawled in ${elapsedSeconds}s`,
        );
        console.log(
            `  orphans=${metrics.orphanCount} | minBlogInlinks=${metrics.minBlogInlinksObserved} | docsOutlinks=${metrics.docsOutlinksCount} | connectGuides=${metrics.connectGuidesCount} | checkedInternalTargets=${metrics.checkedInternalTargetsCount} | brokenLinks=${metrics.brokenLinks.length}`,
        );

        if (!report.ok) {
            console.error('\nSEO link-graph invariant violations:');

            for (const violation of report.violations) {
                console.error(`  - ${violation}`);
            }

            process.exitCode = 1;

            return;
        }

        console.log('All rendered-DOM SEO & link-graph invariants passed.');
    } finally {
        process.off('SIGINT', onSigint);
        process.off('SIGTERM', onSigterm);

        if (!shuttingDown) {
            await cleanup();
        }
    }
}

main().catch((error) => {
    console.error(error instanceof Error ? error.stack || error.message : String(error));
    process.exit(1);
});
