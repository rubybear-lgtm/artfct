// Renders one artifact at a time in Chromium and answers with its text.
//
// Artifacts are untrusted pages, so nothing here depends on the page behaving:
//
// - Chromium cannot resolve any name and every request goes through `answer`,
//   which serves the artifact's own origin from the engine and refuses the rest.
// - Run the container on a network without a route out. That holds even if
//   Chromium is compromised.
// - Every render gets its own browser, killed at the deadline.

import http from 'node:http';
import https from 'node:https';

import { chromium } from 'playwright-core';

const port = Number(process.env.PORT ?? 3000);
const engineUrl = new URL(required('RENDERER_ENGINE_URL'));
const engineClient = engineUrl.protocol === 'https:' ? https : http;
const originSuffix = required('ARTFCT_ARTIFACT_ORIGIN_SUFFIX');
const maxRenders = Number(process.env.RENDERER_MAX_CONCURRENT ?? 2);
const chromiumSandbox = process.env.RENDERER_CHROMIUM_SANDBOX !== 'false';

const MAX_BODY_BYTES = 16 * 1024;
const MAX_TIMEOUT_MS = 30_000;
const MAX_TEXT_CHARS = 2_000_000;

let running = 0;

class RenderError extends Error {
    constructor(status, code) {
        super(code);
        this.status = status;
    }
}

function required(name) {
    const value = process.env[name];

    if (!value) {
        console.error(`${name} is required.`);
        process.exit(1);
    }

    return value;
}

function artifactUrl(value) {
    let url;

    try {
        url = new URL(value);
    } catch {
        throw new RenderError(422, 'invalid_url');
    }

    if (
        url.protocol !== 'https:' ||
        url.username !== '' ||
        url.password !== '' ||
        !url.hostname.endsWith(originSuffix)
    ) {
        throw new RenderError(422, 'not_an_artifact_url');
    }

    return url;
}

/** Asks the engine for one of the artifact's files, as the artifact's host. */
function askEngine(request, headers, url, signal) {
    return new Promise((resolve, reject) => {
        const body = request.postDataBuffer();
        const outgoing = engineClient.request(
            {
                hostname: engineUrl.hostname,
                port: engineUrl.port,
                path: url.pathname + url.search,
                method: request.method(),
                headers: {
                    ...Object.fromEntries(
                        Object.entries(headers).filter(
                            ([name]) => !name.startsWith(':'),
                        ),
                    ),
                    host: url.host,
                    'accept-encoding': 'identity',
                    connection: 'close',
                },
                signal,
            },
            (incoming) => {
                const chunks = [];
                incoming.on('data', (chunk) => chunks.push(chunk));
                incoming.on('error', reject);
                incoming.on('end', () =>
                    resolve({
                        status: incoming.statusCode,
                        headers: Object.fromEntries(
                            Object.entries(incoming.headers).map(
                                ([name, value]) => [
                                    name,
                                    Array.isArray(value)
                                        ? value.join('\n')
                                        : value,
                                ],
                            ),
                        ),
                        body: Buffer.concat(chunks),
                    }),
                );
            },
        );
        outgoing.on('error', reject);
        outgoing.end(body ?? undefined);
    });
}

async function answer(route, origin, signal) {
    const request = route.request();
    const url = new URL(request.url());

    if (url.origin !== origin) {
        return route.abort('blockedbyclient');
    }

    try {
        const response = await askEngine(
            request,
            await request.allHeaders(),
            url,
            signal,
        );

        // A redirect would leave the artifact, or loop.
        if (response.status >= 300 && response.status < 400) {
            return route.abort('blockedbyclient');
        }

        return await route.fulfill(response);
    } catch {
        return route.abort('failed').catch(() => {});
    }
}

/** Runs in the page: what a reader sees, and what charts say to a screen reader. */
function extract(maxChars) {
    const visible = (element) => {
        const box = element.getBoundingClientRect();

        return box.width > 0 && box.height > 0;
    };
    const texts = (selector, read) =>
        [...document.querySelectorAll(selector)]
            .filter(visible)
            .map((element) => (read(element) ?? '').trim())
            .filter((text) => text !== '');
    const labels = texts('[aria-label]', (element) =>
        element.getAttribute('aria-label'),
    );

    return {
        text: [document.body?.innerText ?? '', ...labels]
            .join(' ')
            .slice(0, maxChars),
        title: document.title,
        headings: texts(
            'h1, h2, h3, h4, h5, h6, th',
            (element) => element.innerText,
        ),
    };
}

async function render(url, timeoutMs) {
    const deadline = new AbortController();
    let browser;
    let timer;
    const expired = new Promise((_, reject) => {
        timer = setTimeout(
            () => reject(new RenderError(504, 'timeout')),
            timeoutMs,
        );
    });

    const work = async () => {
        browser = await chromium.launch({
            chromiumSandbox,
            args: [
                '--host-resolver-rules=MAP * ~NOTFOUND',
                '--force-webrtc-ip-handling-policy=disable_non_proxied_udp',
            ],
        });

        // The deadline passed while Chromium was starting.
        if (deadline.signal.aborted) {
            await browser.close();

            return null;
        }

        const context = await browser.newContext({
            serviceWorkers: 'block',
            acceptDownloads: false,
        });
        await context.routeWebSocket(/.*/, (socket) => socket.close());
        await context.route('**/*', (route) =>
            answer(route, url.origin, deadline.signal),
        );

        const page = await context.newPage();
        const response = await page.goto(url.href, {
            waitUntil: 'networkidle',
            timeout: timeoutMs,
        });

        // Without this the engine's error page would be indexed as the artifact.
        if (!response?.ok()) {
            throw new RenderError(502, 'artifact_not_served');
        }

        return page.evaluate(extract, MAX_TEXT_CHARS);
    };

    const working = work();
    working.catch(() => {});

    try {
        return await Promise.race([working, expired]);
    } catch (error) {
        if (error.name === 'TimeoutError') {
            throw new RenderError(504, 'timeout');
        }

        throw error;
    } finally {
        clearTimeout(timer);
        deadline.abort();
        // A page stuck in a loop does not close by itself, so do not wait for it.
        browser?.close().catch(() => {});
    }
}

async function readJson(request) {
    const chunks = [];
    let size = 0;

    for await (const chunk of request) {
        size += chunk.length;

        if (size > MAX_BODY_BYTES) {
            throw new RenderError(413, 'body_too_large');
        }

        chunks.push(chunk);
    }

    try {
        return JSON.parse(Buffer.concat(chunks).toString('utf8')) ?? {};
    } catch {
        throw new RenderError(422, 'invalid_json');
    }
}

async function handleRender(request) {
    const body = await readJson(request);
    const url = artifactUrl(body.url);
    const timeoutMs = Math.min(
        Math.max(Number(body.timeout_ms) || 15_000, 1_000),
        MAX_TIMEOUT_MS,
    );

    if (running >= maxRenders) {
        throw new RenderError(503, 'busy');
    }

    running += 1;

    try {
        return await render(url, timeoutMs);
    } finally {
        running -= 1;
    }
}

const server = http.createServer(async (request, response) => {
    const send = (status, body) => {
        response.writeHead(status, { 'content-type': 'application/json' });
        response.end(JSON.stringify(body));
    };

    if (request.method === 'GET' && request.url === '/health') {
        return send(200, { status: 'ok' });
    }

    if (request.method !== 'POST' || request.url !== '/render') {
        return send(404, { error: 'not_found' });
    }

    try {
        send(200, await handleRender(request));
    } catch (error) {
        const known = error instanceof RenderError;

        // Playwright's messages repeat the signed link.
        if (!known) {
            console.error(
                'render failed:',
                String(error?.message ?? error)
                    .replaceAll(/token=[^\s"'&]+/g, 'token=…')
                    .slice(0, 2000),
            );
        }

        send(known ? error.status : 500, {
            error: known ? error.message : 'render_failed',
        });
    }
});

server.listen(port, () =>
    console.log(`renderer listening on ${server.address().port}`),
);

for (const signal of ['SIGTERM', 'SIGINT']) {
    process.on(signal, () => {
        server.close(() => process.exit(0));
        setTimeout(() => process.exit(0), 10_000).unref();
    });
}
