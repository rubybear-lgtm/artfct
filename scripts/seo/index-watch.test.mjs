import assert from 'node:assert/strict';
import { createVerify, generateKeyPairSync } from 'node:crypto';
import { test } from 'node:test';

import { contentMap } from './content-map.mjs';
import {
    classify,
    parseSitemap,
    planRetired,
    planWrite,
    rowId,
    shouldSubmitSitemap,
} from './index-rules.mjs';
import { watch } from './index-watch.mjs';
import { accessToken } from './search-console.mjs';

const now = new Date('2026-12-28T12:00:00Z');
const loc = 'https://artfct.dev/blog/a-post';
const entry = { loc, lastmod: '2026-12-17' };
const indexed = {
    verdict: 'PASS',
    coverageState: 'Submitted and indexed',
    lastCrawlTime: '2026-12-18T05:02:00Z',
    googleCanonical: loc,
    indexingState: 'INDEXING_ALLOWED',
    robotsTxtState: 'ALLOWED',
    pageFetchState: 'SUCCESSFUL',
};
const unknown = { verdict: 'NEUTRAL', coverageState: 'URL is unknown to Google' };

test('the sitemap parser reads locations, optional dates and escaped characters', () => {
    const xml = `<urlset><url>
        <loc>https://artfct.dev/a?b=1&amp;c=2</loc><lastmod>2026-12-17</lastmod></url>
        <url><loc>https://artfct.dev/docs</loc></url></urlset>`;

    assert.deepEqual(parseSitemap(xml), [
        { loc: 'https://artfct.dev/a?b=1&c=2', lastmod: '2026-12-17' },
        { loc: 'https://artfct.dev/docs', lastmod: null },
    ]);
    assert.throws(() => parseSitemap('<html></html>'), /no URLs/);
    assert.throws(() => parseSitemap('<url><loc>nonsense</loc></url>'), /not a URL/);
    assert.throws(
        () => parseSitemap(`<url><loc></loc></url><url><loc>${loc}</loc></url>`),
        /not a URL/,
    );

    for (const day of ['2026-13-40', '2026-02-30', '2026-1-5', '20261217']) {
        assert.throws(
            () => parseSitemap(`<url><loc>${loc}</loc><lastmod>${day}</lastmod></url>`),
            /not a date/,
        );
    }

    assert.deepEqual(
        parseSitemap(
            '<url><loc>https://artfct.dev</loc><lastmod>2026-12-17T10:00:00Z</lastmod></url>' +
                '<url><loc>https://ARTFCT.dev/</loc></url>',
        ),
        [{ loc: 'https://artfct.dev/', lastmod: '2026-12-17' }],
    );
});

test('a page crawled since it changed is healthy', () => {
    assert.equal(classify(entry, indexed, now).state, 'healthy');
    assert.equal(
        classify(entry, { ...indexed, lastCrawlTime: '2026-12-17T01:00:00Z' }, now).state,
        'healthy',
    );
});

test('an indexed page Google has not recrawled is queued only after the wait', () => {
    const stale = { ...indexed, lastCrawlTime: '2026-12-09T10:00:00Z' };

    assert.equal(classify(entry, stale, new Date('2026-12-23T23:00:00Z')).state, 'waiting');
    assert.equal(classify(entry, stale, new Date('2026-12-24T00:00:00Z')).state, 'request');
});

test('an unindexed page is queued, at once when it carries no date', () => {
    assert.equal(classify(entry, unknown, now).state, 'request');
    assert.equal(classify({ loc, lastmod: null }, unknown, now).state, 'request');
});

test('causes a recrawl cannot fix are problems, never requests', () => {
    for (const cause of [
        { googleCanonical: 'https://artfct.dev/blog/other' },
        { googleCanonical: undefined, userCanonical: 'https://artfct.dev/blog/other' },
        { robotsTxtState: 'DISALLOWED' },
        { indexingState: 'BLOCKED_BY_META_TAG' },
        { pageFetchState: 'SERVER_ERROR' },
    ]) {
        const status = { ...indexed, verdict: 'NEUTRAL', ...cause };

        assert.equal(classify(entry, status, now).state, 'problem', JSON.stringify(cause));
    }
});

test('a cause found before the page changed is waited out, then queued', () => {
    for (const cause of [
        { googleCanonical: 'https://artfct.dev/blog/other' },
        { indexingState: 'BLOCKED_BY_META_TAG' },
        { pageFetchState: 'NOT_FOUND' },
    ]) {
        const status = { ...indexed, verdict: 'NEUTRAL', lastCrawlTime: '2026-12-09T10:00:00Z', ...cause };

        assert.equal(classify(entry, status, new Date('2026-12-20T00:00:00Z')).state, 'waiting');
        assert.equal(classify(entry, status, now).state, 'request');
        assert.equal(classify({ loc, lastmod: null }, status, now).state, 'problem');
    }

    const blocked = { ...indexed, lastCrawlTime: '2026-12-09T10:00:00Z', robotsTxtState: 'DISALLOWED' };

    assert.equal(classify(entry, blocked, now).state, 'problem');
});

test('a page fixed by hand comes back as a request, not as the old problem', async () => {
    const noindex = { ...indexed, verdict: 'NEUTRAL', indexingState: 'BLOCKED_BY_META_TAG' };
    const broken = planWrite({ loc, lastmod: '2026-12-10' }, classify({ loc, lastmod: '2026-12-10' }, noindex, now), undefined, now);
    const fixed = { loc, lastmod: '2026-12-20' };
    const row = { id: broken.id, version: 2, data: { ...broken.data, status: 'done' } };

    assert.equal(planWrite(fixed, classify(fixed, noindex, now), row, now).data.category, 'Indexing queue');
});

test('an open problem row follows a new cause, and a settled one does not', () => {
    const finding = (cause) => classify(entry, { ...indexed, verdict: 'NEUTRAL', ...cause }, now);
    const noindex = finding({ indexingState: 'BLOCKED_BY_META_TAG' });
    const canonical = finding({ googleCanonical: 'https://artfct.dev/blog/other' });
    const { id, data } = planWrite(entry, noindex, undefined, now);
    const row = (status) => ({ id, version: 2, data: { ...data, status } });

    assert.equal(planWrite(entry, noindex, row('open'), now), null);
    assert.match(planWrite(entry, canonical, row('open'), now).data.evidence, /another canonical/);
    assert.equal(planWrite(entry, canonical, row('in_progress'), now), null);
    assert.equal(planWrite(entry, canonical, row('done'), now), null);
});

test('a row is created once, then left alone while the request is pending', () => {
    const finding = classify(entry, unknown, now);
    const created = planWrite(entry, finding, undefined, now);

    assert.equal(created.type, 'create');
    assert.equal(created.version, 0);
    assert.equal(created.data.status, 'open');

    for (const status of ['open', 'in_progress']) {
        const row = { id: created.id, version: 2, data: { ...created.data, status } };

        assert.equal(planWrite(entry, finding, row, now), null);
    }
});

test('a row closes on recovery and reopens for a relapse or a newer change', () => {
    const finding = classify(entry, unknown, now);
    const { id, data } = planWrite(entry, finding, undefined, now);
    const pending = { id, version: 3, data: { ...data, status: 'in_progress' } };
    const closed = planWrite(entry, classify(entry, indexed, now), pending, now);

    assert.equal(closed.data.status, 'done');
    assert.equal(closed.version, 3);

    const done = { id, version: 4, data: { ...data, ...closed.data } };

    assert.equal(planWrite(entry, classify(entry, indexed, now), done, now), null);
    assert.equal(planWrite(entry, finding, done, now).data.status, 'open');

    const closedByHand = { id, version: 4, data: { ...data, status: 'done' } };

    assert.equal(planWrite(entry, finding, closedByHand, now), null);
    assert.equal(
        planWrite({ loc, lastmod: '2026-12-19' }, finding, closedByHand, now).data.status,
        'open',
    );
});

test('a passing change of cause does not undo what a person did', () => {
    const { id, data } = planWrite(entry, classify(entry, unknown, now), undefined, now);
    const broken = classify(entry, { ...unknown, pageFetchState: 'SERVER_ERROR' }, now);

    for (const status of ['in_progress', 'done']) {
        assert.equal(planWrite(entry, broken, { id, version: 2, data: { ...data, status } }, now), null);
    }

    const open = { id, version: 2, data };

    assert.equal(planWrite(entry, broken, open, now).data.category, 'Indexing problem');
});

test('a request made during the wait covers the change it followed', () => {
    const finding = classify(entry, unknown, now);
    const { id, data } = planWrite({ loc, lastmod: '2026-12-01' }, finding, undefined, now);
    const row = (requested_on) => ({
        id,
        version: 2,
        data: { ...data, status: 'in_progress', requested_on },
    });

    assert.equal(planWrite(entry, finding, row('2026-12-18'), now), null);

    const reopened = planWrite(entry, finding, row('2026-12-10'), now);

    assert.equal(reopened.data.status, 'open');
    assert.equal(reopened.data.requested_on, null);
});

test('a problem found by the crawl a person asked for reopens the row', () => {
    const { id, data } = planWrite(entry, classify(entry, unknown, now), undefined, now);
    const row = { id, version: 2, data: { ...data, status: 'in_progress', requested_on: '2026-12-20' } };
    const noindex = (day) =>
        classify(entry, { ...unknown, indexingState: 'BLOCKED_BY_META_TAG', lastCrawlTime: `${day}T05:00:00Z` }, now);
    const reopened = planWrite(entry, noindex('2026-12-22'), row, now);

    assert.equal(reopened.data.status, 'open');
    assert.equal(reopened.data.category, 'Indexing problem');

    const blocked = classify(entry, { ...unknown, robotsTxtState: 'DISALLOWED' }, now);

    assert.equal(planWrite(entry, blocked, row, now).data.category, 'Indexing problem');
    assert.equal(planWrite(entry, noindex('2026-12-18'), row, now), null);
    assert.equal(
        planWrite(entry, noindex('2026-12-22'), { ...row, data: { ...reopened.data, status: 'in_progress' } }, now),
        null,
    );
    assert.equal(
        planWrite(entry, noindex('2026-12-22'), { ...row, data: { ...row.data, status: 'done' } }, now),
        null,
    );
});

test('a page that recovers after a person closed its row can be queued again', () => {
    const undated = { loc, lastmod: null };
    const finding = classify(undated, unknown, now);
    const { id, data } = planWrite(undated, finding, undefined, now);
    const row = { id, version: 2, data: { ...data, status: 'done' } };

    assert.equal(planWrite(undated, finding, row, now), null);

    const recovered = planWrite(undated, classify(undated, indexed, now), row, now);
    const settled = { id, version: 3, data: { ...row.data, ...recovered.data } };

    assert.equal(settled.data.status, 'done');
    assert.equal(planWrite(undated, classify(undated, indexed, now), settled, now), null);
    assert.equal(planWrite(undated, finding, settled, now).data.status, 'open');
});

test('moving a date backwards does not reopen a settled row', () => {
    const finding = classify(entry, unknown, now);
    const { id, data } = planWrite({ loc, lastmod: '2026-12-20' }, finding, undefined, now);

    assert.equal(planWrite(entry, finding, { id, version: 2, data: { ...data, status: 'done' } }, now), null);
});

test('a bare host and its slash are the same page', () => {
    const home = { loc: 'https://artfct.dev/', lastmod: null };

    assert.equal(classify(home, { ...indexed, googleCanonical: 'https://artfct.dev' }, now).state, 'healthy');
});

test('a row someone else created is never touched', () => {
    const row = { id: rowId(loc), version: 1, data: { added_by: 'Vesper', status: 'open' } };

    for (const status of [indexed, unknown]) {
        assert.equal(planWrite(entry, classify(entry, status, now), row, now), null);
    }
});

test('only the watcher\'s own rows are retired when a page leaves the sitemap', () => {
    const rows = [
        { id: 'idx-blog-gone', version: 1, data: { added_by: 'index-watch', status: 'open' } },
        { id: 'rec-01', version: 1, data: { added_by: 'Vesper', status: 'open' } },
        { id: rowId(loc), version: 1, data: { added_by: 'index-watch', status: 'open' } },
    ];

    assert.deepEqual(
        planRetired(rows, [entry], now).map((write) => write.id),
        ['idx-blog-gone'],
    );
});

test('row ids are stable and valid document ids', () => {
    assert.match(rowId('https://artfct.dev/'), /^idx-home-[0-9a-f]{8}$/);
    assert.equal(rowId(loc), rowId(loc));
    assert.notEqual(rowId('https://artfct.dev/a-b'), rowId('https://artfct.dev/a/b'));
    assert.ok(rowId(`https://artfct.dev/${'x'.repeat(300)}`).length <= 128);
});

test('the sitemap is submitted only when Google holds an older one', () => {
    const known = { lastSubmitted: '2026-12-20T00:00:00Z', contents: [{ submitted: '1' }] };

    assert.equal(shouldSubmitSitemap([entry], null), true);
    assert.equal(shouldSubmitSitemap([entry], known), false);
    assert.equal(shouldSubmitSitemap([entry, { loc: 'x', lastmod: null }], known), true);
    assert.equal(shouldSubmitSitemap([{ loc, lastmod: '2026-12-21' }], known), true);
});

/** Google and the content map as in-memory fakes; the map keeps its rows between runs. */
function fakes(statuses) {
    const rows = new Map();
    const calls = { submitted: 0 };
    const sitemap = [...statuses.keys()]
        .map((url) => `<url><loc>${url}</loc><lastmod>2026-12-17</lastmod></url>`)
        .join('');

    return {
        rows,
        calls,
        options: {
            sitemapUrl: 'https://artfct.dev/sitemap.xml',
            now,
            fetchImpl: async () => new Response(sitemap),
            google: {
                sitemap: async () => null,
                submitSitemap: async () => {
                    calls.submitted += 1;
                },
                inspect: async (url) => {
                    const status = statuses.get(url);

                    if (status instanceof Error) {
                        throw status;
                    }

                    return status;
                },
            },
            openMap: async () => ({
                rows: async () => [...rows.values()],
                write: async ({ id, version, data }) => {
                    rows.set(id, { id, version: version + 1, data: { ...rows.get(id)?.data, ...data } });
                },
            }),
        },
    };
}

test('a second run writes no duplicates, and a failed inspection never closes a row', async () => {
    const statuses = new Map([[loc, unknown]]);
    const { rows, options } = fakes(statuses);

    assert.equal((await watch({ ...options, dryRun: false })).rowsWritten, 1);
    assert.equal((await watch({ ...options, dryRun: false })).rowsWritten, 0);
    assert.equal(rows.size, 1);

    statuses.set(loc, new Error('HTTP 500'));

    const summary = await watch({ ...options, dryRun: false });

    assert.equal(summary.inspectionsFailed, 1);
    assert.equal([...rows.values()][0].data.status, 'open');
});

test('a dry run submits nothing, writes nothing and prints no page addresses', async () => {
    const { rows, calls, options } = fakes(new Map([[loc, unknown]]));
    const summary = await watch({ ...options, dryRun: true });

    assert.equal(summary.request, 1);
    assert.equal(calls.submitted, 0);
    assert.equal(rows.size, 0);
    assert.doesNotMatch(JSON.stringify(summary), /artfct\.dev/);
});

test('a failing sitemap call or content map still reports what Google said', async () => {
    const { options } = fakes(new Map([[loc, unknown]]));
    const fail = async () => {
        throw new Error('HTTP 500');
    };
    const summary = await watch({
        ...options,
        dryRun: false,
        google: { ...options.google, sitemap: fail },
        openMap: fail,
    });

    assert.equal(summary.request, 1);
    assert.equal(summary.sitemapFailed, true);
    assert.equal(summary.mapFailed, true);
    assert.equal(summary.rowsWritten, 0);
});

test('service account keys are exchanged through a signed assertion', async () => {
    const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
    let sent;
    const token = await accessToken(
        JSON.stringify({
            type: 'service_account',
            client_email: 'watch@example.iam.gserviceaccount.com',
            private_key: privateKey.export({ type: 'pkcs8', format: 'pem' }),
        }),
        async (_url, init) => {
            sent = init.body;

            return Response.json({ access_token: 'issued' });
        },
        now,
    );
    const [header, claims, signature] = sent.get('assertion').split('.');

    assert.equal(token, 'issued');
    assert.ok(
        createVerify('RSA-SHA256')
            .update(`${header}.${claims}`)
            .verify(publicKey, signature, 'base64url'),
    );
    assert.equal(
        JSON.parse(Buffer.from(claims, 'base64url')).scope,
        'https://www.googleapis.com/auth/webmasters',
    );
});

test('malformed credentials are reported without quoting them', async () => {
    await assert.rejects(accessToken('not-json-secret', fetch), (error) => {
        assert.doesNotMatch(error.message, /secret/);

        return true;
    });
});

test('the content map client pages through rows and surfaces refusals', async () => {
    const requests = [];
    const fetchImpl = async (_url, init) => {
        const { method, params } = JSON.parse(init.body);

        requests.push({ method, params, session: init.headers['Mcp-Session-Id'] });

        const result =
            method === 'initialize'
                ? {}
                : params.name !== 'db_list'
                  ? { isError: true, content: [] }
                  : {
                        structuredContent: params.arguments.cursor
                            ? { documents: [{ id: 'b' }], next_cursor: null }
                            : { documents: [{ id: 'a' }], next_cursor: 'a' },
                    };

        return Response.json({ jsonrpc: '2.0', id: 1, result }, { headers: { 'mcp-session-id': 's1' } });
    };
    const map = await contentMap({ mcpUrl: 'https://x.test/mcp', token: 't', artifactId: 'm', fetchImpl });

    assert.deepEqual((await map.rows()).map((row) => row.id), ['a', 'b']);
    assert.equal(requests.at(-1).session, 's1');
    await assert.rejects(map.write({ type: 'create', id: 'c', version: 0, data: {} }), /refused/);
});
