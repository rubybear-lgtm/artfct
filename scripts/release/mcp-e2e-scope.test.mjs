import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import {
    mkdirSync,
    mkdtempSync,
    readFileSync,
    rmSync,
    writeFileSync,
} from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const scope = fileURLToPath(new URL('./mcp-e2e-scope.sh', import.meta.url));
// Git exports GIT_DIR and friends to hooks. Inherited here, every fixture
// command would act on the real repository instead of the temp one.
const gitEnv = {
    ...Object.fromEntries(
        Object.entries(process.env).filter(([name]) => !name.startsWith('GIT_')),
    ),
    GIT_CONFIG_GLOBAL: '/dev/null',
    GIT_CONFIG_NOSYSTEM: '1',
};

function fixture(t) {
    const cwd = mkdtempSync(join(tmpdir(), 'artfct-mcp-scope-'));
    t.after(() => rmSync(cwd, { recursive: true, force: true }));

    const git = (...args) =>
        execFileSync('git', args, {
            cwd,
            env: gitEnv,
            encoding: 'utf8',
        }).trim();
    const write = (path) => {
        const target = join(cwd, path);
        mkdirSync(dirname(target), { recursive: true });
        writeFileSync(target, 'fixture\n');
    };
    const commit = () => {
        git('add', '-A');
        git('commit', '-m', 'change');

        return git('rev-parse', 'HEAD');
    };
    git('init', '-q');
    git('config', 'user.name', 'Scope Test');
    git('config', 'user.email', 'scope@example.invalid');
    write('app/Mcp/Tools/Existing.php');
    const base = commit();
    const decide = (event, head, compareBase = base, env = gitEnv) =>
        execFileSync('bash', [scope, event, compareBase, head], {
            cwd,
            env,
            encoding: 'utf8',
            stdio: ['ignore', 'pipe', 'pipe'],
        }).trim();

    return { base, cwd, git, write, commit, decide };
}

test('known non-runtime maintenance skips both expensive stacks', (t) => {
    const f = fixture(t);
    const files = [
        'scripts/release/ci-checks.test.mjs',
        'scripts/staging/workflow.test.mjs',
        'skills/artfct-init/scripts/test-init.mjs',
        'CHANGELOG.md',
        '.github/workflows/release-to-production.yml',
        '.github/workflows/claude-code-review.yml',
        'docs/market-analysis.md',
        'presentation.html',
        'resources/js/pages/landing.tsx',
        'public/images/landing/ask.jpg',
    ];

    for (const path of files) {
        f.write(path);
        const head = f.commit();
        assert.equal(f.decide('pull_request', head), 'false', path);
    }

    const head = f.git('rev-parse', 'HEAD');
    assert.equal(f.decide('push', head), 'true');
    assert.equal(f.decide('workflow_dispatch', head), 'true');
    assert.equal(f.decide('unexpected_event', head), 'true');
});

test('mixed PR, unknown paths, real runtime, contract, and relevant tests always run', (t) => {
    const f = fixture(t);
    const cases = [
        'app/Mcp/Tools/NewTool.php',
        'app/Services/Artifacts/Publisher.php',
        'backend/src/routes.rs',
        'backend-core/src/runtime.rs',
        'backend-server/src/main.rs',
        'openapi/artfct.yaml',
        'resources/guidance/diagrams.md',
        'resources/templates/dashboard/files/SKILL.md',
        'docs/mcp-runbook.md',
        'docs/new.md',
        'docs/self-hosted.md',
        'docs/specs/22-openai-plugin-listing.md',
        'docs/composio-toolkit.md',
        'THIRD_PARTY_NOTICES.md',
        'docs/specs/36-design-system.md',
        'README.md',
        'resources/js/pages/artifacts/show.tsx',
        'resources/js/new.tsx',
        'resources/css/app.css',
        'public/images/new.png',
        'resources/js/pages/oauth/authorize.tsx',
        'resources/js/pages/welcome.tsx',
        'tests/Browser/McpAppsBrowserTest.php',
        'tests/Feature/McpContractTest.php',
        'scripts/mcp-e2e-stack.sh',
        'scripts/self-hosted-local.sh',
        'scripts/release/smoke.mjs',
        'scripts/release/new-unknown.test.mjs',
        'charts/artfct/values.yaml',
        '.github/workflows/ci.yml',
        '.github/workflows/self-hosted-release.yml',
        'composer.lock',
        'package-lock.json',
        'unknown/new.md',
        'unknown/new.txt',
    ];

    for (const path of cases) {
        f.git('reset', '--hard', f.base);
        f.write('CHANGELOG.md');
        f.write(path);
        assert.equal(f.decide('pull_request', f.commit()), 'true', path);
    }
});

test('runtime deletion and runtime-to-doc rename both force full runs', (t) => {
    const f = fixture(t);
    f.git('rm', 'app/Mcp/Tools/Existing.php');
    assert.equal(f.decide('pull_request', f.commit()), 'true');
    f.git('reset', '--hard', f.base);
    mkdirSync(join(f.cwd, 'docs'));
    f.git('mv', 'app/Mcp/Tools/Existing.php', 'docs/market-analysis.md');
    assert.equal(f.decide('pull_request', f.commit()), 'true');
});

test('no changes, unknown commits, malformed args and filenames fail closed', (t) => {
    const f = fixture(t);
    assert.equal(f.decide('pull_request', f.base), 'true');
    assert.equal(f.decide('pull_request', '1'.repeat(40)), 'true');
    assert.equal(f.decide('pull_request', '--help'), 'true');
    assert.equal(f.decide('pull_request', f.base, ''), 'true');
    f.write('docs/malformed\nname.md');
    assert.equal(f.decide('pull_request', f.commit()), 'true');
});

test('invalid or partial diff output does not count as a safe skip', (t) => {
    const f = fixture(t);
    const bin = join(f.cwd, 'bin');
    mkdirSync(bin);
    writeFileSync(join(bin, 'git'), '#!/bin/sh\nprintf CHANGELOG.md\n', {
        mode: 0o755,
    });
    const env = { ...gitEnv, PATH: `${bin}:${process.env.PATH}` };
    assert.equal(f.decide('pull_request', f.base, f.base, env), 'true');
    writeFileSync(join(bin, 'git'), '#!/bin/sh\nexit 1\n');
    assert.equal(f.decide('pull_request', f.base, f.base, env), 'true');
});

// Execute the actual workflow shell, rather than reimplementing its loader.
test('workflow trusts base policy, fails full on bootstrap, and ignores a replaced PR helper', (t) => {
    const f = fixture(t);
    const ci = readFileSync(
        new URL('../../.github/workflows/ci.yml', import.meta.url),
        'utf8',
    );
    const step = ci.split('id: scope\n')[1].split('  mcp_e2e:\n')[0];
    const run = step.split('        run: |\n')[1].replace(/^ {10}/gm, '');
    const output = join(f.cwd, '.git', 'github-output');

    function workflow(base, head, event = 'pull_request') {
        writeFileSync(output, '');
        execFileSync('bash', ['-c', run], {
            cwd: f.cwd,
            env: {
                ...gitEnv,
                BASE_SHA: base,
                HEAD_SHA: head,
                EVENT_NAME: event,
                GITHUB_OUTPUT: output,
            },
            stdio: ['ignore', 'pipe', 'pipe'],
        });

        return readFileSync(output, 'utf8').trim();
    }

    const helper = 'scripts/release/mcp-e2e-scope.sh';
    f.write(helper);
    writeFileSync(join(f.cwd, helper), readFileSync(scope));
    const trustedBase = f.commit();
    f.write('CHANGELOG.md');
    const safeHead = f.commit();
    assert.equal(
        workflow(f.base, safeHead),
        'run=true',
        'initial base has no policy',
    );
    assert.equal(workflow(trustedBase, safeHead), 'run=false');
    assert.equal(workflow('invalid', safeHead), 'run=true');
    assert.equal(workflow('1'.repeat(40), safeHead), 'run=true');
    assert.equal(
        workflow(trustedBase, safeHead, 'workflow_dispatch'),
        'run=true',
    );
    assert.equal(workflow(trustedBase, safeHead, 'push'), 'run=true');

    writeFileSync(join(f.cwd, helper), 'echo false\n');
    f.write('app/Mcp/Tools/NewTool.php');
    assert.equal(workflow(trustedBase, f.commit()), 'run=true');
    f.git('rm', helper);
    assert.equal(workflow(trustedBase, f.commit()), 'run=true');
});
