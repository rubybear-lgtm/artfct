import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import http from 'node:http';
import { after, before, test } from 'node:test';

const HOST = 'acme--abc123def4567.artifacts.test:8443';
const LINK = `https://${HOST}/p/abc123def4567/?token=signed-link`;

let engine;
let outsider;
let renderer;
let endpoint;
let pages;
const engineRequests = [];
const outsiderRequests = [];

function listen(handler) {
    return new Promise((resolve) => {
        const server = http.createServer(handler);
        server.on('upgrade', (request, socket) => {
            handler(request, null);
            socket.destroy();
        });
        server.listen(0, '127.0.0.1', () => resolve(server));
    });
}

async function render(html, body = {}) {
    pages = { '/p/abc123def4567/': html };
    const response = await fetch(`${endpoint}/render`, {
        method: 'POST',
        body: JSON.stringify({ url: LINK, timeout_ms: 8000, ...body }),
    });

    return { status: response.status, body: await response.json() };
}

before(async () => {
    engine = await listen((request, response) => {
        const path = new URL(request.url, 'http://engine').pathname;
        engineRequests.push({
            path,
            host: request.headers.host,
            cookie: request.headers.cookie,
        });

        if (path === '/p/abc123def4567/data.json') {
            response.writeHead(200, { 'content-type': 'application/json' });
            response.end('{"revenue":"Revenue is 42 million"}');
        } else if (path === '/p/abc123def4567/away') {
            response.writeHead(302, {
                location: `http://127.0.0.1:${outsider.address().port}/redirected`,
            });
            response.end();
        } else if (pages[path]) {
            response.writeHead(200, {
                'content-type': 'text/html; charset=utf-8',
                'set-cookie':
                    'artfct_access=signed-link; Path=/; HttpOnly; Secure; SameSite=Strict',
            });
            response.end(pages[path]);
        } else {
            response.writeHead(403, { 'content-type': 'text/html' });
            response.end('<h1>This link has expired and cannot be opened</h1>');
        }
    });
    outsider = await listen((request, response) => {
        outsiderRequests.push(request.url);
        response?.writeHead(200, { 'access-control-allow-origin': '*' });
        response?.end('reached');
    });
    renderer = spawn('node', ['server.mjs'], {
        cwd: import.meta.dirname,
        env: {
            ...process.env,
            PORT: '0',
            RENDERER_ENGINE_URL: `http://127.0.0.1:${engine.address().port}`,
            ARTFCT_ARTIFACT_ORIGIN_SUFFIX: '.artifacts.test:8443',
            RENDERER_MAX_CONCURRENT: '1',
        },
        stdio: ['ignore', 'pipe', 'inherit'],
    });
    const line = await new Promise((resolve) =>
        renderer.stdout.once('data', (data) => resolve(String(data))),
    );
    endpoint = `http://127.0.0.1:${line.match(/(\d+)\s*$/)[1]}`;
});

after(() => {
    renderer.kill();
    engine.close();
    outsider.close();
});

test('reads what a page shows after its scripts run', async () => {
    const { status, body } =
        await render(`<title>Q3</title><div id="root"></div>
        <div hidden><h2>Hidden heading</h2></div>
        <script type="module">
            const { revenue } = await (await fetch('data.json')).json();
            document.querySelector('#root').innerHTML =
                '<h1>Results</h1><p>' + revenue + '</p>' +
                '<svg width="10" height="10" aria-label="Revenue grew 40 percent"></svg>';
        </script>`);

    assert.equal(status, 200);
    assert.match(body.text, /Revenue is 42 million/);
    assert.match(body.text, /Revenue grew 40 percent/);
    assert.equal(body.title, 'Q3');
    assert.deepEqual(body.headings, ['Results']);

    const data = engineRequests.find(({ path }) => path.endsWith('data.json'));
    assert.equal(data.host, HOST);
    assert.equal(data.cookie, 'artfct_access=signed-link');
});

test('a page reaches nothing but its own origin', async () => {
    const target = `127.0.0.1:${outsider.address().port}`;
    assert.equal(
        await (await fetch(`http://${target}/control`)).text(),
        'reached',
    );
    outsiderRequests.length = 0;

    const { status, body } = await render(`<div id="out"></div>
        <img src="http://${target}/image">
        <iframe src="http://${target}/frame"></iframe>
        <script type="module">
            const attempts = {
                fetch: () => fetch('http://${target}/fetch', { mode: 'no-cors' }),
                redirect: () => fetch('away', { mode: 'no-cors' }),
                socket: () => new Promise((resolve, reject) => {
                    const socket = new WebSocket('ws://${target}/socket');
                    socket.onmessage = resolve;
                    socket.onclose = socket.onerror = () => reject(new Error('closed'));
                }),
                engine: () => fetch('http://127.0.0.1:${engine.address().port}/v1/usage', { mode: 'no-cors' }),
            };
            navigator.sendBeacon('http://${target}/beacon', 'x');
            const lines = [];
            for (const [name, attempt] of Object.entries(attempts)) {
                lines.push(name + '=' + await attempt().then(() => 'reached', () => 'blocked'));
            }
            document.querySelector('#out').textContent = lines.join(' ');
        </script>`);

    assert.equal(status, 200);
    assert.match(
        body.text,
        /fetch=blocked redirect=blocked socket=blocked engine=blocked/,
    );
    assert.deepEqual(outsiderRequests, []);
});

test('an engine refusal is a failure and not the text of the artifact', async () => {
    const { status, body } = await render(undefined);

    assert.equal(status, 502);
    assert.deepEqual(body, { error: 'artifact_not_served' });
});

test('a page that never settles times out, and the next one still renders', async () => {
    for (const script of [
        'for (;;) {}',
        'setInterval(() => fetch("data.json"), 50)',
    ]) {
        const started = Date.now();
        const { status, body } = await render(
            `<p>stuck</p><script>${script}</script>`,
            { timeout_ms: 2000 },
        );
        assert.equal(status, 504, script);
        assert.deepEqual(body, { error: 'timeout' });
        assert.ok(Date.now() - started < 5000);
    }

    assert.equal((await render('<p>fine</p>')).body.text, 'fine');
});

test('only an artifact link is opened', async () => {
    for (const url of [
        'http://acme--abc123def4567.artifacts.test/',
        'https://artifacts.test.evil.example/',
        'https://user:pass@acme--x.artifacts.test/',
        'https://169.254.169.254/latest/meta-data/',
        'file:///etc/passwd',
        'not a url',
        null,
    ]) {
        const { status } = await render('<p>x</p>', { url });
        assert.equal(status, 422, String(url));
    }
});

test('a render beyond the limit is asked to come back', async () => {
    const slow = render('<script>for (;;) {}</script>', { timeout_ms: 2000 });
    await new Promise((resolve) => setTimeout(resolve, 300));
    assert.equal((await render('<p>x</p>')).status, 503);
    await slow;
});
