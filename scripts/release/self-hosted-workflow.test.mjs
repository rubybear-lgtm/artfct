import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const read = (path) => readFileSync(resolve(root, path), 'utf8');
const release = read('.github/workflows/self-hosted-release.yml');

/** Runs the workflow's own gate script, the way the job does. */
function gate(env) {
    const [, script] = release.match(
        /name: Check the branch, version[^\n]*\n\s+run: \|\n([\s\S]*?)\n\n/,
    );

    try {
        execFileSync('bash', ['-c', script], {
            cwd: root,
            env: { PATH: process.env.PATH, ...env },
            encoding: 'utf8',
            stdio: 'pipe',
        });

        return 'accepted';
    } catch (error) {
        return error.stdout;
    }
}

const version = read('charts/artfct/Chart.yaml').match(
    /^appVersion: '(.+)'$/m,
)[1];
const ready = {
    GITHUB_REF: 'refs/heads/main',
    VERSION: version,
    REGISTRY: 'registry.example.com',
};

test('only a person can start a self-hosted release', () => {
    const [, triggers] = release.match(/\non:\n([\s\S]*?)\nconcurrency:/);
    assert.deepEqual(triggers.match(/^ {2}\w+:/gm), ['  workflow_dispatch:']);
});

test('a self-hosted release stops when something is missing', () => {
    assert.match(gate({ ...ready, GITHUB_REF: 'refs/heads/x' }), /from main/);
    assert.match(gate({ ...ready, VERSION: 'latest' }), /must look like/);
    assert.match(gate({ ...ready, VERSION: '99.0.0' }), /another appVersion/);
    assert.match(gate({ ...ready, REGISTRY: '' }), /SELF_HOSTED_REGISTRY/);

    const hasKey = /const PUBLIC_KEY = '[A-Za-z0-9+/]{43}='/.test(
        read('app/Services/Billing/EnterpriseLicenseService.php'),
    );
    assert.match(gate(ready), hasKey ? /accepted/ : /license public key/);
});

test('images are scanned before they are pushed, and none trusts a test license', () => {
    assert.ok(
        release.indexOf('self-hosted-local.sh scan') <
            release.indexOf('docker push'),
    );
    assert.doesNotMatch(release, /web-test/);
    assert.doesNotMatch(
        read('scripts/self-hosted/web.Dockerfile'),
        /TEST_LICENSE_PUBLIC_KEY/,
    );
});
