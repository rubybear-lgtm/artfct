#!/usr/bin/env node
// RUB-718: the review page's highlights and select-to-comment, in a real
// browser against the real Laravel app, the real Worker, the real injected
// script and a real isolated frame origin.
//
//   npm run build && scripts/mcp-e2e-stack.sh up
//   node scripts/review-highlights-e2e.mjs
//   scripts/mcp-e2e-stack.sh down
//
// SHOTS_DIR=<dir> also writes desktop and mobile screenshots of the Page tab.
//
// Frames are https://<slug>--<id>.artfct.dev, so a self-signed TLS proxy sits
// in front of the local Worker and Chromium resolves *.artfct.dev to it. The
// stack's `php -S` sends /build/* through Laravel, so it is restarted here with
// Laravel's static-file router.
import { execFileSync, spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { mkdtempSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import http from 'node:http';
import https from 'node:https';
import { tmpdir } from 'node:os';
import path from 'node:path';

import { chromium } from 'playwright';

import {
    check,
    failureCount,
    laravel,
    run,
    Session,
    worker,
} from './isolation/lib.mjs';

const root = path.resolve(import.meta.dirname, '..');
const stateDir = path.join(root, '.mcp-e2e');
const env = Object.fromEntries(
    readFileSync(path.join(stateDir, 'env'), 'utf8')
        .split('\n')
        .filter((line) => line.includes('='))
        .map((line) => [
            line.slice(0, line.indexOf('=')),
            line.slice(line.indexOf('=') + 1),
        ]),
);
const shots = process.env.SHOTS_DIR;
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function serveLaravelWithStaticFiles() {
    const pidFile = path.join(stateDir, 'laravel.pid');

    try {
        process.kill(Number(readFileSync(pidFile, 'utf8')));
    } catch {
        // Already stopped.
    }

    await sleep(500);
    const server = spawn(
        'php',
        [
            '-S',
            new URL(laravel).host,
            path.join(
                root,
                'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php',
            ),
        ],
        {
            cwd: path.join(root, 'public'),
            env: { ...process.env, ...env },
            detached: true,
            stdio: 'ignore',
        },
    );
    server.unref();
    // `scripts/mcp-e2e-stack.sh down` stops it with the rest of the stack.
    writeFileSync(pidFile, String(server.pid));

    for (let i = 0; i < 60; i++) {
        if (await fetch(`${laravel}/up`).catch(() => null)) {
            return;
        }

        await sleep(250);
    }

    throw new Error('Laravel did not come back');
}

// A page on another origin, for the frame to be navigated to. It keeps every
// message it receives.
const ELSEWHERE = `<!doctype html><title>elsewhere</title><p>elsewhere</p>`;

async function tlsProxy() {
    const dir = mkdtempSync(path.join(tmpdir(), 'rub718-'));
    execFileSync(
        'openssl',
        [
            'req',
            '-x509',
            '-newkey',
            'rsa:2048',
            '-nodes',
            '-days',
            '1',
            '-subj',
            '/CN=artfct.dev',
            '-keyout',
            `${dir}/key.pem`,
            '-out',
            `${dir}/cert.pem`,
        ],
        { stdio: 'ignore' },
    );
    const target = new URL(worker);
    const server = https.createServer(
        {
            key: readFileSync(`${dir}/key.pem`),
            cert: readFileSync(`${dir}/cert.pem`),
        },
        (request, response) => {
            if (request.headers.host.startsWith('elsewhere.')) {
                response.writeHead(200, { 'Content-Type': 'text/html' });
                response.end(ELSEWHERE);

                return;
            }

            const upstream = http.request(
                {
                    host: target.hostname,
                    port: target.port,
                    method: request.method,
                    path: request.url,
                    headers: request.headers,
                },
                (answer) => {
                    response.writeHead(answer.statusCode, answer.headers);
                    answer.pipe(response);
                },
            );
            request.pipe(upstream);
        },
    );
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));

    return server;
}

async function publish(token, content, id = null) {
    const sha = createHash('sha256').update(content).digest('hex');
    const headers = { Authorization: `Bearer ${token}` };
    const created = await fetch(
        `${worker}/v1/artifacts${id ? `/${id}/versions` : ''}`,
        {
            method: 'POST',
            headers: { ...headers, 'Content-Type': 'application/json' },
            body: JSON.stringify({
                mode: id ? 'replace' : 'permanent',
                tier: 'secure',
                title: `Rollout plan ${run}`,
                description: 'review highlights e2e',
                thumbnail: '',
                preview_blurred: false,
                provenance: {},
                manifest: {
                    entrypoint: 'index.html',
                    external_origins: [],
                    files: [
                        {
                            path: 'index.html',
                            sha256: sha,
                            size_bytes: Buffer.byteLength(content),
                            content_type: 'text/html',
                        },
                    ],
                },
            }),
        },
    );

    if (!created.ok) {
        throw new Error(
            `publish answered ${created.status}: ${await created.text()}`,
        );
    }

    const artifactId = id ?? (await created.json()).id;
    const upload = await fetch(
        `${worker}/v1/artifacts/${artifactId}/files/${sha}`,
        {
            method: 'PUT',
            headers,
            body: content,
        },
    );

    if (!upload.ok) {
        throw new Error(
            `upload answered ${upload.status}: ${await upload.text()}`,
        );
    }

    return artifactId;
}

const pageHtml = (pilot) => `<!doctype html>
<html><head><meta charset="utf-8"><title>Rollout plan</title>
<style>body{font:16px/1.5 system-ui;margin:24px;color:#222;background:#fff}h2{text-transform:uppercase;font-size:14px}</style></head>
<body>
<!-- ${run}: identical bytes would return an earlier run's artifact -->
<h1>Rollout plan</h1>
<p id="growth">Revenue grew <b>12%</b> in Q3. Costs stayed flat.</p>
<h2 id="next">Next steps</h2>
<p id="pilot">${pilot}</p>
<svg width="160" height="60" aria-label="chart" id="chart"><rect width="40" height="50" y="10" fill="#701A24"/><rect x="60" width="40" height="30" y="30" fill="#aaa"/></svg>
</body></html>`;

const highlighted = (frame) =>
    frame.evaluate(() => {
        const marked = CSS.highlights.get('artfct-review');

        return marked ? [...marked].map((range) => range.toString()) : [];
    });

async function until(probe, what, ms = 8000) {
    const end = Date.now() + ms;

    while (Date.now() < end) {
        if (await probe().catch(() => false)) {
            return true;
        }

        await sleep(100);
    }

    console.log(`timed out: ${what}`);

    return false;
}

await serveLaravelWithStaticFiles();
const proxy = await tlsProxy();
const id = await publish(
    env.ARTFCT_INTEGRATION_TOKEN,
    pageHtml('Ship the pilot to two teams.'),
);

const session = new Session('admin@northwind.example');
await session.signIn();

const browser = await chromium.launch({
    args: [
        `--host-resolver-rules=MAP *.artfct.dev 127.0.0.1:${proxy.address().port}`,
        '--ignore-certificate-errors',
    ],
});
const context = await browser.newContext({
    ignoreHTTPSErrors: true,
    viewport: { width: 1280, height: 900 },
});
await context.addCookies(
    [...session.jar].map(([name, value]) => ({ name, value, url: laravel })),
);
const page = await context.newPage();
const errors = [];
page.on('pageerror', (error) => errors.push(error.message));

const frameElement = () =>
    page.locator('iframe[data-testid="review-frame"]').elementHandle();
const artifactFrame = async () => (await frameElement()).contentFrame();
const openPageTab = async () => {
    await page.goto(`${laravel}/a/${id}/review`);
    await page
        .getByRole('navigation', { name: 'Review sections' })
        .getByRole('button', { name: 'Page', exact: true })
        .click();
};
const tinker = (code) =>
    execFileSync('php', ['artisan', 'tinker', '--execute', code], {
        cwd: root,
        env: { ...process.env, ...env },
        encoding: 'utf8',
    }).trim();
const commentCount = () =>
    Number(
        tinker(
            `echo App\\Models\\ArtifactComment::query()->where('artifact_id', '${id}')->count();`,
        ),
    );

try {
    // The normal viewer is served what was published, with no review script.
    await page.goto(`${laravel}/a/${id}`);
    const viewerFrame = await (
        await page.waitForSelector('iframe')
    ).contentFrame();
    await viewerFrame.waitForSelector('#growth');
    check(
        'the normal viewer frame has no review script',
        (await viewerFrame.locator('script').count()) === 0,
    );

    await page.goto(`${laravel}/a/${id}/review`);
    await page.getByLabel('Question').fill('Is the rollout plan ready?');
    await page.getByLabel('Seats, one per line').fill('Claude seat');
    await page.getByRole('button', { name: 'Start review' }).click();
    await page.getByRole('heading', { name: 'Reviewers' }).waitFor();
    await openPageTab();

    const bar = page.getByTestId('review-selection');
    await bar.waitFor();
    let frame = await artifactFrame();
    const frameUrl = new URL(frame.url());
    check(
        'the frame is on its own isolated origin',
        frameUrl.host.endsWith(`--${id}.artfct.dev`),
        frameUrl.origin,
    );
    check(
        'the frame sandbox is unchanged',
        (await (await frameElement()).getAttribute('sandbox')) ===
            'allow-scripts allow-same-origin allow-popups allow-forms',
    );
    check(
        'the frame cannot read the app window',
        await frame.evaluate(() => {
            try {
                return window.parent.document === null;
            } catch {
                return true;
            }
        }),
    );

    // Everything the app sends into the frame from here on.
    const recordMessages = () =>
        frame.evaluate(() => {
            window.received = [];
            window.addEventListener('message', (event) =>
                window.received.push(event.data),
            );
        });
    await recordMessages();

    // Select real text with the mouse, then post with real clicks.
    await frame.locator('#pilot').click({ clickCount: 3 });
    const offered = page.getByRole('button', { name: 'Comment on selection' });
    await offered.waitFor();
    check(
        'a selection in the frame is offered in the app',
        (await bar.textContent()).includes('Ship the pilot to two teams.'),
    );
    check('selecting posts nothing', commentCount() === 0);

    if (shots) {
        mkdirSync(shots, { recursive: true });
        await page.screenshot({ path: `${shots}/desktop-selection.png` });
    }

    await offered.click();
    check('attaching the quote posts nothing', commentCount() === 0);
    await page
        .getByRole('textbox', { name: 'Review comment' })
        .fill('Which two teams?');
    await page.locator('#review-composer button[type="submit"]').click();
    check(
        'the posted comment is highlighted on the page',
        await until(
            async () =>
                (await highlighted(frame)).includes(
                    'Ship the pilot to two teams.',
                ),
            'highlight',
        ),
        JSON.stringify(await highlighted(frame)),
    );
    check('one comment was posted', commentCount() === 1);

    // A text-transform must not change the stored quote.
    await frame.locator('#next').click({ clickCount: 3 });
    await offered.click();
    await page
        .getByRole('textbox', { name: 'Review comment' })
        .fill('Who owns these?');
    await page.locator('#review-composer button[type="submit"]').click();
    check(
        'a transformed heading is anchored by its own text',
        await until(
            async () => (await highlighted(frame)).includes('Next steps'),
            'heading highlight',
        ),
        JSON.stringify(await highlighted(frame)),
    );

    // A quote across inline markup.
    await frame.locator('#growth').evaluate((paragraph) => {
        const range = document.createRange();
        range.setStart(paragraph.firstChild, 0);
        range.setEnd(paragraph.lastChild, ' in Q3.'.length);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
    });
    await offered.click();
    await page
        .getByRole('textbox', { name: 'Review comment' })
        .fill('Source for this?');
    await page.locator('#review-composer button[type="submit"]').click();
    check(
        'a quote across inline markup is highlighted',
        await until(
            async () =>
                (await highlighted(frame)).includes('Revenue grew 12% in Q3.'),
            'inline highlight',
        ),
        JSON.stringify(await highlighted(frame)),
    );

    const sent = await frame.evaluate(() => window.received);
    const keys = new Set(
        sent.flatMap((message) => [
            ...Object.keys(message),
            ...(message.quotes ?? []).flatMap(Object.keys),
        ]),
    );
    check(
        'the app sends the frame only quotes and their context',
        sent.length > 0 &&
            [...keys].sort().join() === 'prefix,quote,quotes,suffix,type',
        [...keys].join(),
    );
    const traffic = JSON.stringify(sent);
    check(
        'no comment body, seat, name or token goes into the frame',
        ![
            'Which two teams?',
            'Claude seat',
            'admin@northwind.example',
            'token',
        ].some((secret) => traffic.includes(secret)),
    );

    // The script itself takes orders only from the app.
    const before = JSON.stringify(await highlighted(frame));
    await frame.evaluate(() =>
        window.postMessage(
            {
                type: 'artfct:review-quotes',
                quotes: [{ quote: 'Costs stayed flat.' }],
            },
            '*',
        ),
    );
    await sleep(500);
    check(
        'the script ignores quotes that do not come from the app',
        JSON.stringify(await highlighted(frame)) === before,
    );

    // The artifact shares the script's window, so it can forge a selection. It
    // can only fill the offer; it cannot post, and it cannot post by asking.
    const forge = (target, quote) =>
        target.evaluate((text) => {
            window.top.postMessage(
                {
                    type: 'artfct:review-selection',
                    selection: { quote: text, prefix: '', suffix: '' },
                },
                '*',
            );
            window.top.postMessage(
                {
                    type: 'artfct:review-comment',
                    body: 'Approved, ship it',
                    request_changes: false,
                },
                '*',
            );
        }, quote);
    await forge(frame, 'Forged by the page itself');
    await until(
        async () => (await bar.textContent()).includes('Forged by the page'),
        'forged offer',
    );
    await sleep(500);
    check('a forged message posts nothing', commentCount() === 3);

    // Another window: a frame nested inside the artifact.
    await frame.evaluate(() => {
        const nested = document.createElement('iframe');
        nested.name = 'nested';
        document.body.appendChild(nested);
    });
    await forge(
        frame.childFrames().find((child) => child.name() === 'nested'),
        'Forged by a nested frame',
    );
    await sleep(500);
    check(
        'a message from a nested frame is ignored',
        !(await bar.textContent()).includes('nested frame'),
    );

    // The same window on another origin: the page navigates itself away.
    await frame.evaluate(() => {
        window.location.href = 'https://elsewhere.artfct.dev/';
    });
    await until(
        async () =>
            (await artifactFrame()).url().startsWith('https://elsewhere.'),
        'navigation',
    );
    frame = await artifactFrame();
    await frame.waitForSelector('p');
    await recordMessages();
    await forge(frame, 'Forged from another origin');
    await sleep(500);
    check(
        'a message from another origin in the same frame is ignored',
        !(await bar.textContent()).includes('another origin'),
    );
    // Resolve one quote behind the page's back, then post: the reload brings a
    // changed set of quotes, which the app sends to the frame's own origin only.
    tinker(
        `App\\Models\\ArtifactComment::query()->where('artifact_id', '${id}')->where('quote', 'like', 'Revenue%')->update(['resolved_at' => now()]);`,
    );
    await page
        .getByRole('textbox', { name: 'Review comment' })
        .fill('A page-level comment.');
    await page.locator('#review-composer button[type="submit"]').click();
    await page.getByText('A page-level comment.').first().waitFor();
    await sleep(500);
    check(
        'quotes are never delivered to another origin',
        (await frame.evaluate(() => window.received.length)) === 0,
    );

    // Text a script draws is not in the page the server reads.
    await openPageTab();
    await bar.waitFor();
    frame = await artifactFrame();
    await frame.evaluate(() => {
        const drawn = document.createElement('p');
        drawn.id = 'drawn';
        drawn.textContent = 'Figure drawn by a script';
        document.body.appendChild(drawn);
    });
    await frame.locator('#drawn').click({ clickCount: 3 });
    await offered.click();
    await page
        .getByRole('textbox', { name: 'Review comment' })
        .fill('This figure is wrong.');
    await page.locator('#review-composer button[type="submit"]').click();
    check(
        'content that cannot be anchored takes a page-level comment',
        await until(
            async () =>
                (await page.getByText('cannot be anchored').count()) > 0 &&
                commentCount() === 5,
            'fallback toast',
        ),
    );

    if (shots) {
        await openPageTab();
        await bar.waitFor();
        frame = await artifactFrame();
        await until(
            async () => (await highlighted(frame)).length === 2,
            'shots',
        );
        await page.screenshot({
            path: `${shots}/desktop-highlights.png`,
            fullPage: true,
        });
        await page.setViewportSize({ width: 390, height: 844 });
        await openPageTab();
        await bar.waitFor();
        frame = await artifactFrame();
        await sleep(500);
        await frame.locator('#pilot').click({ clickCount: 3 });
        await offered.waitFor();
        await page.screenshot({ path: `${shots}/mobile-selection.png` });
        await offered.click();
        await sleep(800);
        await page.screenshot({ path: `${shots}/mobile-composer.png` });
        await page.setViewportSize({ width: 1280, height: 900 });
    }

    // A new version drops the quoted sentence.
    await publish(
        env.ARTFCT_INTEGRATION_TOKEN,
        pageHtml('The pilot is cancelled.'),
        id,
    );
    await openPageTab();
    await bar.waitFor();
    frame = await artifactFrame();
    await until(
        async () => (await highlighted(frame)).includes('Next steps'),
        'v2 highlight',
    );
    check(
        'a missing quote is no longer highlighted',
        !(await highlighted(frame)).includes('Ship the pilot to two teams.'),
    );
    check(
        'a missing quote shows as Outdated',
        (await page.getByText('Outdated', { exact: true }).count()) === 1,
    );

    if (shots) {
        await page.screenshot({
            path: `${shots}/desktop-outdated.png`,
            fullPage: true,
        });
    }

    check('no page errors', errors.length === 0, errors.join('; '));
} finally {
    await browser.close();
    proxy.close();
}

console.log(
    failureCount() === 0 ? 'all checks passed' : `${failureCount()} failed`,
);
process.exit(failureCount() === 0 ? 0 : 1);
