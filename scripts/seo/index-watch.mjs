/**
 * Submits the sitemap to Search Console, checks how Google holds every page in
 * it, and queues the pages that need a person to click Request indexing.
 *
 *     node scripts/seo/index-watch.mjs [--dry-run]
 *
 * Google has no API for requesting indexing of ordinary pages, which is why the
 * last step is a queue. The repository is public, so this prints counts only:
 * page-level findings go to the team's content map.
 */

import { pathToFileURL } from 'node:url';

import { contentMap } from './content-map.mjs';
import {
    classify,
    parseSitemap,
    planRetired,
    planWrite,
    rowId,
    shouldSubmitSitemap,
} from './index-rules.mjs';
import { accessToken, searchConsole } from './search-console.mjs';

/**
 * @param {{
 *   sitemapUrl: string,
 *   dryRun: boolean,
 *   now: Date,
 *   fetchImpl: typeof fetch,
 *   google: ReturnType<typeof searchConsole> | null,
 *   map: Awaited<ReturnType<typeof contentMap>> | null,
 * }} options
 */
export async function watch({ sitemapUrl, dryRun, now, fetchImpl, google, map }) {
    const response = await fetchImpl(sitemapUrl);

    if (!response.ok) {
        throw new Error(`The sitemap returned HTTP ${response.status}.`);
    }

    const entries = parseSitemap(await response.text());
    const summary = {
        urls: entries.length,
        sitemapSubmitted: false,
        healthy: 0,
        waiting: 0,
        request: 0,
        problem: 0,
        inspectionsFailed: 0,
        rowsWritten: 0,
        writesFailed: 0,
        dryRun,
    };

    if (!google) {
        return summary;
    }

    if (shouldSubmitSitemap(entries, await google.sitemap(sitemapUrl))) {
        if (!dryRun) {
            await google.submitSitemap(sitemapUrl);
        }

        summary.sitemapSubmitted = !dryRun;
    }

    const rows = map ? await map.rows() : [];
    const rowsById = new Map(rows.map((row) => [row.id, row]));
    const writes = planRetired(rows, entries, now);

    for (const entry of entries) {
        let status;

        try {
            status = await google.inspect(entry.loc);
        } catch {
            summary.inspectionsFailed += 1;
            continue;
        }

        const finding = classify(entry, status, now);
        const write = planWrite(entry, finding, rowsById.get(rowId(entry.loc)), now);

        summary[finding.state] += 1;

        if (write) {
            writes.push(write);
        }
    }

    if (dryRun || !map) {
        return summary;
    }

    for (const write of writes) {
        try {
            await map.write(write);
            summary.rowsWritten += 1;
        } catch {
            summary.writesFailed += 1;
        }
    }

    return summary;
}

async function main() {
    const dryRun = process.argv.includes('--dry-run');
    const env = (name) => process.env[name]?.trim() || null;
    const credentials = env('GSC_CREDENTIALS_JSON');
    const siteUrl = env('GSC_SITE_URL');
    const token = env('ARTFCT_SEO_BOT_TOKEN');

    if (!dryRun && !(credentials && siteUrl && token)) {
        throw new Error(
            'Set GSC_CREDENTIALS_JSON, GSC_SITE_URL and ARTFCT_SEO_BOT_TOKEN, or pass --dry-run.',
        );
    }

    const summary = await watch({
        sitemapUrl: env('SITEMAP_URL') ?? 'https://artfct.dev/sitemap.xml',
        dryRun,
        now: new Date(),
        fetchImpl: fetch,
        google:
            credentials && siteUrl
                ? searchConsole({
                      token: await accessToken(credentials, fetch),
                      siteUrl,
                      fetchImpl: fetch,
                  })
                : null,
        map: token
            ? await contentMap({
                  mcpUrl: env('ARTFCT_MCP_URL') ?? 'https://artfct.dev/mcp',
                  token,
                  artifactId: env('CONTENT_MAP_ID') ?? '3wbcahxr6wswd',
                  fetchImpl: fetch,
              })
            : null,
    });

    console.log(JSON.stringify(summary, null, 2));

    if (summary.inspectionsFailed > 0 || summary.writesFailed > 0) {
        process.exitCode = 1;
    }
}

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
    main().catch((error) => {
        console.error(error.message);
        process.exitCode = 1;
    });
}
