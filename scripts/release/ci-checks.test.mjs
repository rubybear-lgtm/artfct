import assert from 'node:assert/strict';
import { test } from 'node:test';

import {
    assertRequiredChecksSucceeded,
    isIgnoredCheck,
    isFinishedReleaseRun,
    isOwnRun,
    latestChecksByName,
} from './ci-checks.mjs';

test('A5: Railway preview / deploy statuses are ignored', () => {
    assert.equal(
        isIgnoredCheck({
            context: 'artfct - web',
            name: 'artfct - web',
        }),
        true,
    );
    assert.equal(
        isIgnoredCheck({
            context: 'artfct - staging-web',
            name: 'artfct - staging-web',
        }),
        true,
    );
    assert.equal(
        isIgnoredCheck({
            name: 'Railway Preview',
            appSlug: 'railway',
        }),
        true,
    );
    assert.equal(
        isIgnoredCheck({
            name: 'Pest (browser)',
            appSlug: 'github-actions',
        }),
        false,
    );
    assert.equal(
        isIgnoredCheck({
            name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
            appSlug: 'github-actions',
        }),
        false,
    );
    assert.equal(
        isIgnoredCheck({
            name: 'Workers Builds: artfct-engine',
            appSlug: 'cloudflare-workers-and-pages',
        }),
        false,
    );
    assert.equal(
        isIgnoredCheck({
            name: 'GitGuardian Security Checks',
            appSlug: 'gitguardian',
        }),
        false,
    );
});

test('A3: rejects when one required check failed and names it', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [
            {
                name: 'Pest (browser)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                status: 'completed',
                conclusion: 'failure',
                appSlug: 'github-actions',
            },
            {
                name: 'application',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
        ],
        listCommitStatuses: async () => [
            { context: 'artfct - web', state: 'pending' },
        ],
    });

    assert.equal(result.ok, false);
    assert.equal(result.code, 'checks_failed');
    assert.deepEqual(result.failed, [
        'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
    ]);
    assert.match(
        result.message,
        /MCP local end-to-end \(Postgres \+ Worker \+ hosted OAuth\)/,
    );
});

test('A4: waits for a pending check then rejects and names it', async () => {
    let now = 0;
    let polls = 0;
    const sleeps = [];

    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 100,
        pollIntervalMs: 25,
        sleep: async (ms) => {
            sleeps.push(ms);
            now += ms;
        },
        now: () => now,
        listCheckRuns: async () => {
            polls += 1;

            return [
                {
                    name: 'Pest (browser)',
                    status: 'in_progress',
                    conclusion: null,
                    appSlug: 'github-actions',
                },
                {
                    name: 'application',
                    status: 'completed',
                    conclusion: 'success',
                    appSlug: 'github-actions',
                },
                {
                    name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                    status: 'completed',
                    conclusion: 'success',
                    appSlug: 'github-actions',
                },
            ];
        },
        listCommitStatuses: async () => [],
    });

    assert.equal(result.ok, false);
    assert.equal(result.code, 'checks_pending_timeout');
    assert.ok(polls >= 2, `expected multiple polls, got ${polls}`);
    assert.ok(sleeps.length >= 1, 'expected to wait between polls');
    assert.deepEqual(result.pending, ['Pest (browser)']);
    assert.match(result.message, /Pest \(browser\)/);
});

test('A5: all required checks green are accepted; Railway statuses ignored', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [
            {
                name: 'Pest (browser)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'application',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'Release readiness: OpenAPI, contract and hosted MCP checks',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'Workers Builds: artfct-engine-staging',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'cloudflare-workers-and-pages',
            },
        ],
        listCommitStatuses: async () => [
            { context: 'artfct - staging-web', state: 'success' },
            { context: 'artfct - web', state: 'failure' },
        ],
    });

    assert.equal(result.ok, true);
    assert.ok(
        result.checks.every(
            (c) => c.conclusion === 'success' || c.conclusion === 'skipped',
        ),
    );
    assert.equal(
        result.checks.some((c) => /artfct -/i.test(c.name)),
        false,
    );
});

test('A5: empty or incomplete required checks are rejected', async () => {
    const empty = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [],
        listCommitStatuses: async () => [],
    });

    assert.equal(empty.ok, false);
    assert.equal(empty.code, 'checks_missing');

    const incomplete = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [
            {
                name: 'application',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
        ],
        listCommitStatuses: async () => [],
    });

    assert.equal(incomplete.ok, false);
    assert.equal(incomplete.code, 'checks_missing');
    assert.ok(incomplete.failed?.includes('Pest (browser)'));
});

test('A5: latest check run per name wins over an older failure', async () => {
    const latest = latestChecksByName([
        {
            name: 'Pest (browser)',
            status: 'completed',
            conclusion: 'failure',
            id: 1,
            completedAt: '2026-10-31T10:00:00.000Z',
        },
        {
            name: 'Pest (browser)',
            status: 'completed',
            conclusion: 'success',
            id: 2,
            completedAt: '2026-10-31T11:00:00.000Z',
        },
    ]);

    assert.equal(latest.length, 1);
    assert.equal(latest[0].conclusion, 'success');

    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [
            {
                name: 'Pest (browser)',
                status: 'completed',
                conclusion: 'failure',
                appSlug: 'github-actions',
                completedAt: '2026-10-31T10:00:00.000Z',
                id: 1,
            },
            {
                name: 'Pest (browser)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
                completedAt: '2026-10-31T11:00:00.000Z',
                id: 2,
            },
            {
                name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                status: 'completed',
                conclusion: 'skipped',
                appSlug: 'github-actions',
                completedAt: '2026-10-31T11:00:00.000Z',
                id: 3,
            },
            {
                name: 'application',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
                completedAt: '2026-10-31T11:00:00.000Z',
                id: 4,
            },
        ],
        listCommitStatuses: async () => [],
    });

    assert.equal(result.ok, true);
});

test('A5: a failed non-Railway check is rejected', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: () => 0,
        listCheckRuns: async () => [
            {
                name: 'Pest (browser)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'application',
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
            },
            {
                name: 'Workers Builds: artfct-engine',
                status: 'completed',
                conclusion: 'failure',
                appSlug: 'cloudflare-workers-and-pages',
            },
        ],
        listCommitStatuses: async () => [],
    });

    assert.equal(result.ok, false);
    assert.equal(result.code, 'checks_failed');
    assert.deepEqual(result.failed, ['Workers Builds: artfct-engine']);
});

test("the running Action's own check run is not waited on", async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        ownRunId: '777',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: (() => {
            let tick = 0;

            return () => tick++;
        })(),
        listCheckRuns: async () => [
            ...['Pest (browser)', 'application'].map((name) => ({
                name,
                status: 'completed',
                conclusion: 'success',
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/100/job/1',
            })),
            {
                name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
                status: 'completed',
                conclusion: 'skipped',
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/100/job/2',
            },
            {
                name: 'Release to production',
                status: 'in_progress',
                conclusion: null,
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/777/job/9',
            },
        ],
    });

    assert.equal(result.ok, true);
});

test('another release run that is still pending is still waited on', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        ownRunId: '777',
        timeoutMs: 1,
        pollIntervalMs: 1,
        sleep: async () => {},
        now: (() => {
            let tick = 0;

            return () => tick++;
        })(),
        listCheckRuns: async () => [
            {
                name: 'Release to production',
                status: 'in_progress',
                conclusion: null,
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/778/job/9',
            },
        ],
    });

    assert.equal(result.ok, false);
    assert.equal(result.code, 'checks_pending_timeout');
});

test('isOwnRun matches only the exact run id path segment', () => {
    const url = 'https://github.com/o/r/actions/runs/1234/job/5';

    assert.equal(isOwnRun({ detailsUrl: url }, '1234'), true);
    assert.equal(isOwnRun({ detailsUrl: url }, '234'), false);
    assert.equal(isOwnRun({ detailsUrl: url }, undefined), false);
    assert.equal(isOwnRun({}, '1234'), false);
});

const passingRequiredChecks = () => [
    ...['Pest (browser)', 'application'].map((name) => ({
        name,
        status: 'completed',
        conclusion: 'success',
        appSlug: 'github-actions',
    })),
    {
        name: 'MCP local end-to-end (Postgres + Worker + hosted OAuth)',
        status: 'completed',
        conclusion: 'skipped',
        appSlug: 'github-actions',
    },
];

test('a non-required job skipped by its own condition does not fail the gate', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        sleep: async () => {},
        listCheckRuns: async () => [
            ...passingRequiredChecks(),
            {
                name: 'Stripe signature mutation pilot',
                status: 'completed',
                conclusion: 'skipped',
                appSlug: 'github-actions',
            },
        ],
    });

    assert.equal(result.ok, true);
});

test('a skipped required check still fails the gate', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        sleep: async () => {},
        listCheckRuns: async () =>
            passingRequiredChecks().map((check) =>
                check.name === 'Pest (browser)'
                    ? { ...check, conclusion: 'skipped' }
                    : check,
            ),
    });

    assert.equal(result.ok, false);
    assert.deepEqual(result.failed, ['Pest (browser)']);
});

test('requested agent reviews never block the production CI gate', async () => {
    const advisoryChecks = [
        {
            name: 'Claude advisory provider',
            status: 'in_progress',
            conclusion: null,
        },
        {
            name: 'OpenCode advisory provider',
            status: 'queued',
            conclusion: null,
        },
        { name: 'claude-review', status: 'completed', conclusion: 'failure' },
        {
            name: 'specialist-review',
            status: 'completed',
            conclusion: 'timed_out',
        },
        { name: 'claude', status: 'completed', conclusion: 'cancelled' },
    ].map((check) => ({ ...check, appSlug: 'github-actions' }));

    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        sleep: async () => assert.fail('advisory checks must not wait'),
        listCheckRuns: async () => [
            ...passingRequiredChecks(),
            ...advisoryChecks,
        ],
    });

    assert.equal(result.ok, true);
    assert.deepEqual(
        result.checks,
        passingRequiredChecks().map(({ name, conclusion }) => ({
            name,
            conclusion,
        })),
    );
});

test('only the exact GitHub Actions advisory check names are optional', async () => {
    const strictChecks = [
        { name: 'specialist-review', appSlug: 'gitguardian' },
        {
            name: 'claude-review additional security gate',
            appSlug: 'github-actions',
        },
        { name: 'specialist-review' },
        {
            name: 'Workers Builds: artfct-engine',
            appSlug: 'cloudflare-workers-and-pages',
        },
        { name: 'GitGuardian Security Checks', appSlug: 'gitguardian' },
    ];

    for (const check of strictChecks) {
        assert.equal(isIgnoredCheck(check), false, check.name);
        const result = await assertRequiredChecksSucceeded({
            sha: 'abc',
            sleep: async () => {},
            listCheckRuns: async () => [
                ...passingRequiredChecks(),
                { ...check, status: 'completed', conclusion: 'failure' },
            ],
        });
        assert.equal(result.ok, false);
        assert.deepEqual(result.failed, [check.name]);
    }
});

test('a non-required job that failed still fails the gate', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        sleep: async () => {},
        listCheckRuns: async () => [
            ...passingRequiredChecks(),
            {
                name: 'Stripe signature mutation pilot',
                status: 'completed',
                conclusion: 'failure',
                appSlug: 'github-actions',
            },
        ],
    });

    assert.equal(result.ok, false);
    assert.deepEqual(result.failed, ['Stripe signature mutation pilot']);
});

test('an earlier failed release run on the same commit does not block the next one', async () => {
    const result = await assertRequiredChecksSucceeded({
        sha: 'abc',
        ownRunId: '777',
        sleep: async () => {},
        listCheckRuns: async () => [
            ...passingRequiredChecks(),
            {
                name: 'Release to production',
                status: 'completed',
                conclusion: 'failure',
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/555/job/1',
            },
            {
                name: 'Release to production',
                status: 'in_progress',
                conclusion: null,
                appSlug: 'github-actions',
                detailsUrl: 'https://github.com/o/r/actions/runs/777/job/9',
            },
        ],
    });

    assert.equal(result.ok, true);
});

test('isFinishedReleaseRun keeps a release run that is still going', () => {
    assert.equal(
        isFinishedReleaseRun({
            name: 'Release to production',
            status: 'completed',
            conclusion: 'failure',
        }),
        true,
    );
    assert.equal(
        isFinishedReleaseRun({
            name: 'Release to production',
            status: 'in_progress',
            conclusion: null,
        }),
        false,
    );
    assert.equal(
        isFinishedReleaseRun({
            name: 'application',
            status: 'completed',
            conclusion: 'failure',
        }),
        false,
    );
});
