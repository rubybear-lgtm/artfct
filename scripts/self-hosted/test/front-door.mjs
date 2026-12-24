// Who the front door lets in. The stack is started with ranges that this
// container is outside of, first with no load balancer to trust and then with
// one at this container's own address.
import https from 'node:https';

import { APP, artifactUrl, check } from './lib.mjs';

const ALLOWED = '10.98.0.1';
const ALLOWED_AI_TOOL = '10.99.0.1';
const OUTSIDE = '203.0.113.9';

const answered = (status) => status >= 200 && status < 500;

/** The status, or `dropped` when the connection closes without an answer. */
function visit(address, from) {
    const [method, path] = address.includes(' ')
        ? address.split(' ')
        : ['GET', address];
    const [, origin, target] = (path.startsWith('https:') ? path : APP + path)
        // Keeps a path as written, which `new URL(path, base)` would not.
        .match(/^(https:\/\/[^/]+)(.*)$/);
    const { hostname, port } = new URL(origin);

    return new Promise((resolve) => {
        https
            .request(
                {
                    method,
                    hostname,
                    port,
                    path: target,
                    agent: false,
                    headers: from ? { 'x-forwarded-for': from } : {},
                },
                (response) => {
                    response.resume();
                    resolve(response.statusCode);
                },
            )
            // Anything else, such as a certificate error, is not a refusal.
            .on('error', (error) =>
                resolve(error.code === 'ECONNRESET' ? 'dropped' : error.code),
            )
            .end();
    });
}

async function table(rows) {
    for (const [name, path, from, wanted] of rows) {
        check(name, await visit(path, from), wanted);
    }
}

const ARTIFACT = artifactUrl('0000000000000');
const POLIS = `${process.env.POLIS_BASE_URL}/.well-known/idp-metadata`;

const rows = {
    direct: [
        ['an address outside the ranges is dropped', '/login', null, 'dropped'],
        [
            'an address the caller wrote does not get it in',
            '/login',
            ALLOWED,
            'dropped',
        ],
        ['artifact hosts drop it too', ARTIFACT, ALLOWED, 'dropped'],
        ['so does the sign-in service', POLIS, ALLOWED, 'dropped'],
    ],
    balanced: [
        [
            'a load balancer passes on an allowed address',
            '/login',
            ALLOWED,
            answered,
        ],
        ['also to an artifact host', ARTIFACT, ALLOWED, answered],
        ['and to the sign-in service', POLIS, ALLOWED, answered],
        [
            'a load balancer passes on an outside address',
            '/login',
            OUTSIDE,
            'dropped',
        ],
        [
            'an allowed address written in front of the real one does not count',
            '/login',
            `${ALLOWED}, ${OUTSIDE}`,
            'dropped',
        ],
        [
            'an AI tool outside its narrower ranges is refused',
            '/mcp',
            ALLOWED,
            403,
        ],
        ['the ChatGPT address too', '/mcp/chatgpt', ALLOWED, 403],
        [
            'an AI tool inside them reaches the MCP server',
            '/mcp',
            ALLOWED_AI_TOOL,
            405,
        ],
        // Other spellings of a closed address must not open it.
        ...[
            '//mcp',
            '/%6dcp',
            '/MCP',
            '/index.php/mcp',
            '/frankenphp-worker.php/mcp',
        ].map((path) => [
            `${path} does not go around that`,
            path,
            ALLOWED,
            (status) => [403, 404].includes(status),
        ]),
        ...[
            'POST /internal/worker-events',
            'POST /index.php/internal/worker-events',
            'POST /frankenphp-worker.php/internal/worker-events',
            'POST /v1/internal/org-settings',
        ].map((path) => [`${path} is closed`, path, ALLOWED, 404]),
        [
            'an app page cannot be asked for through a PHP file',
            '/frankenphp-worker.php/login',
            ALLOWED,
            404,
        ],
    ],
};

await table(rows[process.argv[2]]);
