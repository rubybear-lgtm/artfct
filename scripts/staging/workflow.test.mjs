import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

function read(relativePath) {
    return readFileSync(resolve(root, relativePath), 'utf8');
}

test('ci.yml keeps required isolated gates and never waits on Railway preview status', () => {
    const ci = read('.github/workflows/ci.yml');

    assert.match(ci, /^name:\s*ci\b/m);
    assert.match(ci, /^\s+application:\s*$/m);
    assert.match(
        ci,
        /name:\s*'Release readiness: OpenAPI, contract and hosted MCP checks'/,
    );
    assert.match(ci, /name:\s*Pest \(browser\)/);
    assert.match(
        ci,
        /name:\s*MCP local end-to-end \(Postgres \+ Worker \+ hosted OAuth\)/,
    );
    assert.match(ci, /name:\s*Hosted MCP application contract gate/);
    assert.match(ci, /^\s+secrets:\s*$/m);

    assert.doesNotMatch(ci, /up\.railway\.app/);
    assert.doesNotMatch(ci, /web-artfct-pr-/);
    assert.doesNotMatch(ci, /environment:\s*staging/);
    assert.doesNotMatch(ci, /MCP_LIVE_TOKEN_/);
    assert.doesNotMatch(ci, /RAILWAY_API_TOKEN/);
    assert.doesNotMatch(ci, /prDeploy/i);
});

test('advisory PR reviews are label-requested, never triggered on every push', () => {
    for (const [path, label, gate] of [
        ['claude-code-review.yml', 'review:primary', 'claude'],
        ['opencode-review.yml', 'review:specialists', 'specialist-review'],
    ]) {
        const workflow = read('.github/workflows/' + path);
        // Only label-added PR events can start these workflows, regardless of
        // whether a previously requested label is still on the PR.
        assert.match(
            workflow,
            /^on:\n {2}pull_request:\n {4}types: \[labeled\]\n\n/m,
        );
        assert.doesNotMatch(
            workflow,
            /^ {2}(?:push|pull_request_target|workflow_dispatch):/m,
        );

        const job = workflow.split('\n  ' + gate + ':\n')[1];
        const condition = job.match(
            /^ {4}if: >-\n([\s\S]*?)\n {4}runs-on:/m,
        )?.[1];
        assert.ok(condition, path + ' review has no job condition');
        assert.ok(
            condition.includes("github.event.label.name == '" + label + "' &&"),
        );
        assert.match(condition, /github.event.sender.type == 'User' &&/);
        assert.match(condition, /github.event.pull_request.state == 'open' &&/);
        assert.match(
            condition,
            /github.event.pull_request.head.repo.full_name == github.repository &&/,
        );
        assert.match(
            condition,
            /github.event.pull_request.user.type != 'Bot' &&/,
        );
        assert.match(condition, /!github.event.pull_request.draft/);

        // An unrelated label must not cancel the requested review on that PR.
        assert.match(
            workflow,
            /^ {2}group:.*github.event.pull_request.number.*github.event.label.name.*$/m,
        );
    }

    const specialists = read('.github/workflows/opencode-review.yml');
    assert.match(specialists, /vars.OPENCODE_REVIEW_ENABLED == 'true' &&/);

    // The separate @claude mention workflow is already opt-in.
    const mentions = read('.github/workflows/claude.yml');
    assert.doesNotMatch(mentions, /^ {2}(?:push|pull_request):/m);
    assert.match(mentions, /contains\(github.event.comment.body, '@claude'\)/);
});

test('mcp-live.yml is dispatch-only, staging-environment gated, and validates the target before smoke', () => {
    const workflow = read('.github/workflows/mcp-live.yml');

    assert.match(workflow, /^name:\s*mcp-live\b/m);
    assert.match(workflow, /workflow_dispatch:/);
    assert.doesNotMatch(workflow, /pull_request:/);
    assert.doesNotMatch(workflow, /push:/);
    assert.match(workflow, /environment:\s*staging/);
    assert.match(workflow, /scripts\/staging\/assert-target\.mjs/);
    assert.match(workflow, /scripts\/mcp-live-smoke\.mjs/);
    assert.match(workflow, /staging\.artfct\.dev/);
    assert.doesNotMatch(workflow, /https:\/\/(?:www\.)?artfct\.dev(?:\/|"|'|\s|$)/);
});

test('staging-acceptance.yml is opt-in, verifies SHA, and never triggers on every PR', () => {
    const workflow = read('.github/workflows/staging-acceptance.yml');

    assert.match(workflow, /^name:\s*Staging acceptance\b/m);
    assert.match(workflow, /workflow_dispatch:/);
    assert.doesNotMatch(workflow, /pull_request:/);
    assert.doesNotMatch(workflow, /^\s+push:/m);
    assert.match(workflow, /environment:\s*staging/);
    assert.match(workflow, /inputs:\s*\n\s+sha:/);
    assert.match(workflow, /authorize_mutations:/);
    assert.match(workflow, /scripts\/staging\/accept\.mjs/);
    assert.doesNotMatch(workflow, /up\.railway\.app/);
    assert.doesNotMatch(workflow, /web-artfct-pr-/);
    // Default dispatch stays read-only: smoke requires explicit mutation auth.
    assert.match(
        workflow,
        /if:\s*\$\{\{\s*inputs\.run_smoke\s*&&\s*inputs\.authorize_mutations\s*\}\}/,
    );
    assert.match(workflow, /run_smoke requires authorize_mutations=true/);
    assert.match(workflow, /args\+=\(--mutating\)/);
    assert.match(workflow, /ACCEPT_SHA:\s*\$\{\{\s*inputs\.sha\s*\}\}/);
});

test('hosted staging smoke expects artifact-db when it is released to the test organizations', () => {
    for (const path of ['mcp-live.yml', 'staging-acceptance.yml']) {
        const workflow = read('.github/workflows/' + path);
        const smoke = workflow.split('      - name: Run hosted MCP smoke suite')[1];

        assert.ok(smoke, path + ' omitted the hosted MCP smoke step');
        assert.match(
            smoke,
            /^ {10}MCP_LIVE_ARTIFACT_DATA: '1'$/m,
            path + ' must enable the expanded staging catalog expectation',
        );
    }
});

test('ci.yml runs staging script tests and actionlint without renaming application', () => {
    const ci = read('.github/workflows/ci.yml');

    assert.match(ci, /^\s+staging_scripts:\s*$/m);
    assert.match(ci, /node --test scripts\/staging\/\*\.test\.mjs/);
    assert.match(ci, /^\s+actionlint:\s*$/m);
    assert.match(ci, /run:\s*actionlint -color/);
    assert.match(
        ci,
        /needs:[\s\S]*staging_scripts[\s\S]*actionlint[\s\S]*secrets/,
    );
    // Required status check name must stay exactly `application`.
    assert.match(ci, /^\s+application:\s*$/m);
});

test('Railway IaC files only describe staging and production, not PR preview envs', () => {
    const staging = read('.railway/staging.ts');
    const production = read('.railway/production.ts');
    const readme = read('.railway/README.md');

    assert.match(staging, /branch:\s*"develop"/);
    assert.match(staging, /staging\.artfct\.dev/);
    assert.doesNotMatch(staging, /prDeploy/i);
    assert.doesNotMatch(staging, /previewEnvironment/i);
    assert.doesNotMatch(staging, /artfct-pr-/);

    assert.match(production, /checkSuites:\s*true/);
    assert.doesNotMatch(production, /prDeploy/i);
    assert.doesNotMatch(production, /previewEnvironment/i);
    assert.doesNotMatch(production, /artfct-pr-/);

    assert.match(readme, /prDeploys/i);
    assert.match(readme, /RUB-519/);
});
