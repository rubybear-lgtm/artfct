/**
 * RUB-726: a client that gives up mid-upload must not leave write locks behind.
 * RUB-702: a slow upload must not hold the team quota lock.
 *
 * Runs the Worker built by `scripts/mcp-e2e-stack.sh up` directly in workerd
 * (`wrangler dev` proxies requests, so a client reset never reaches the
 * Worker), blocks an upload on the team quota lock while it holds its file
 * lock, resets the connection, and checks that every lock it took is released.
 */
import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import http from 'node:http';
import { setTimeout as sleep } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { convertV4MiniflareOptions, Miniflare } from 'miniflare';

const root = fileURLToPath(new URL('..', import.meta.url));
const env = Object.fromEntries(
    fs
        .readFileSync(`${root}.mcp-e2e/env`, 'utf8')
        .split('\n')
        .filter((line) => line.includes('='))
        .map((line) => {
            const at = line.indexOf('=');

            return [
                line.slice(0, at),
                line.slice(at + 1).replace(/^"|"$/g, ''),
            ];
        }),
);
const config = fs.readFileSync(`${root}backend/wrangler.jsonc`, 'utf8');
const setting = (name) =>
    config.match(new RegExp(`"${name}":\\s*"([^"]+)"`))[1];

const miniflare = new Miniflare(
    convertV4MiniflareOptions({
        modules: [
            { type: 'ESModule', path: `${root}backend/build/index.js` },
            {
                type: 'CompiledWasm',
                path: `${root}backend/build/index_bg.wasm`,
            },
        ],
        modulesRoot: `${root}backend/build`,
        compatibilityDate: setting('compatibility_date'),
        bindings: {
            ARTFCT_JWT_ISSUER: env.ORG_JWT_ISSUER,
            ARTFCT_JWT_AUDIENCE: env.ORG_JWT_AUDIENCE,
        },
        unsafeDirectSockets: [{ host: '127.0.0.1', port: 0 }],
        kvNamespaces: { ARTIFACTS_KV: setting('id') },
        d1Databases: { ARTIFACTS_DB: setting('database_id') },
        r2Buckets: { ARTIFACTS_BUCKET: setting('bucket_name') },
        resourcePersistencePath: `${root}.mcp-e2e/wrangler/v3`,
    }),
);

try {
    const url = await miniflare.unsafeGetDirectURL();
    const database = await miniflare.getD1Database('ARTIFACTS_DB');
    const authorization = `Bearer ${env.ARTFCT_INTEGRATION_DEPLOY_TOKEN}`;
    const body = Buffer.from(`${crypto.randomUUID()}\n`);
    const hash = crypto.createHash('sha256').update(body).digest('hex');
    const quotaKey = 'org:zz-mcp-e2e:quota';

    const create = (content) =>
        fetch(new URL('/v1/artifacts', url), {
            method: 'POST',
            headers: {
                authorization,
                'content-type': 'application/json',
            },
            body: JSON.stringify({
                thumbnail: 'https://artfct.dev/og-image.svg',
                preview_blurred: false,
                mode: 'permanent',
                tier: 'private',
                sharing: 'private',
                edit_access: 'view',
                title: 'Aborted upload',
                description: 'RUB-726',
                provenance: {},
                manifest: {
                    entrypoint: 'index.html',
                    external_origins: [],
                    files: [
                        {
                            path: 'index.html',
                            content_type: 'text/html',
                            size_bytes: content.length,
                            sha256: crypto
                                .createHash('sha256')
                                .update(content)
                                .digest('hex'),
                        },
                    ],
                },
            }),
        });

    const created = await create(body);
    assert.equal(created.status, 201, await created.clone().text());
    const { id } = await created.json();

    const send = (artifact, sha256, bytes, length) => {
        const request = http.request(
            new URL(`/v1/artifacts/${artifact}/files/${sha256}`, url),
            {
                method: 'PUT',
                headers: {
                    authorization,
                    'content-type': 'text/html',
                    'content-length': length,
                },
            },
        );
        request.on('error', () => {});
        request.write(bytes);

        return request;
    };

    const stalled = send(id, hash, body.subarray(0, 1), body.length);
    await sleep(1000);
    const other = await create(Buffer.from(`${crypto.randomUUID()}\n`));
    assert.equal(other.status, 201, 'a stalled upload blocked the team');
    stalled.socket.resetAndDestroy();
    await sleep(3000);
    console.log('ok - a stalled upload does not block another publish');

    const heldLocks = async () =>
        (
            await database
                .prepare('SELECT content_hash FROM blob_locks WHERE owner != ?')
                .bind('abort-test')
                .all()
        ).results.map((row) => row.content_hash);

    await database
        .prepare(
            'INSERT INTO blob_locks (content_hash, owner, expires_at) VALUES (?, ?, ?)',
        )
        .bind(quotaKey, 'abort-test', '2999-01-01T00:00:00+00:00')
        .run();

    const upload = send(id, hash, body, body.length);
    upload.end();

    let held = [];

    for (let waited = 0; waited < 2000 && held.length === 0; waited += 50) {
        await sleep(50);
        held = await heldLocks();
    }

    assert.ok(held.includes(hash), 'the upload never took its file lock');
    upload.socket.resetAndDestroy();
    await sleep(6000);

    assert.deepEqual(await heldLocks(), [], 'the aborted upload left locks');
    await database
        .prepare('DELETE FROM blob_locks WHERE owner = ?')
        .bind('abort-test')
        .run();
    console.log('ok - an aborted upload releases its locks');
} finally {
    await miniflare.dispose();
}
