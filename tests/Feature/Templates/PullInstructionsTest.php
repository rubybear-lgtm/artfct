<?php

use App\Contracts\UsageContract;
use App\Enums\FeatureReleaseState;
use App\Enums\Plan;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\Billing\FakeUsage;
use App\Services\FeatureFlags;
use App\Services\Templates\TemplateCatalog;
use Illuminate\Support\Facades\Http;

/*
 * RUB-705: pull_template returns the template's instructions, so an agent has
 * them when it needs them. They are read after the pull, so they must never
 * send the agent to pull or deploy a second copy.
 */

function pullForInstructions(string $token, string $template, string $requestId): array
{
    return test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'pull_template', 'arguments' => ['template' => $template, 'request_id' => $requestId]],
    ])->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent');
}

test('pull_template returns the instructions on a new pull and on a retry', function (string $key) {
    configureArtifactLinks();
    foreach (['artifact-templates', 'artifact-db'] as $feature) {
        FeatureRelease::factory()->create(['key' => $feature, 'state' => FeatureReleaseState::Released]);
    }
    app(FeatureFlags::class)->flush();
    app()->bind(UsageContract::class, FakeUsage::class);
    config(['services.worker.base_url' => 'https://worker.test']);
    Http::fake([
        'worker.test/v1/orgs/*/usage' => Http::response(['storage_bytes' => 0, 'artifacts_this_period' => 0]),
        'worker.test/v1/artifacts' => Http::response([
            'id' => ARTIFACT_LINK_ID, 'version' => 1, 'url' => 'https://worker.test/p/'.ARTIFACT_LINK_ID,
            'tier' => 'secure', 'sharing' => 'team', 'missing_files' => [],
        ], 201),
    ]);
    $token = remoteMcpToken(Team::factory()->create(['plan' => Plan::Team]));

    $pulled = pullForInstructions($token, $key, 'same-request');
    $retried = pullForInstructions($token, $key, 'same-request');

    $skill = app(TemplateCatalog::class)->find($key)->skill;

    expect($pulled['created'])->toBeTrue()
        ->and($retried['created'])->toBeFalse()
        ->and($retried['instructions'])->toBe($pulled['instructions'])
        ->and($pulled['instructions'])->toBe(
            "You have pulled this template: it is published as artifact {$pulled['id']}. Fill in that artifact as described below. Do not pull it again or deploy it as a new artifact. The pull step below is done: skip it. Still run any search for related work, and ignore this artifact in the results.\n\n"
            .trim((string) preg_replace('/^---\n.*?\n---\n/s', '', $skill))
        )
        ->not->toContain("\n---\nname:");
})->with(['announcements', 'dashboard', 'deck-starter', 'doc-starter', 'handoffs', 'kanban', 'post-starter', 'team-wiki']);

test('no template tells the agent to copy files from a plugin folder', function () {
    foreach (app(TemplateCatalog::class)->all() as $template) {
        expect($template->skill)->not->toMatch('#(assets|skills)/[a-z/-]*starter|[Cc]opy the starter#', $template->key);
    }
});

test('the starter instructions say a pull already published the page', function (string $key) {
    $skill = app(TemplateCatalog::class)->find($key)->skill;

    expect($skill)->toMatch('/This publishes the (new )?(doc|deck|post), so keep its `id`/')
        ->toMatch('/if you already have an `id` from a pull/i');
})->with(['doc-starter', 'deck-starter', 'post-starter']);

test('no template tells the agent to pull again once it has the page', function () {
    foreach (app(TemplateCatalog::class)->all() as $template) {
        foreach (explode("\n", $template->skill) as $line) {
            if (preg_match('/call `pull_template`/i', $line) === 1) {
                expect($line)->toMatch('/already have an `id` from a pull/', "{$template->key}: {$line}");
            }

            expect($line)->not->toMatch('/(?<!do not )(pull (it|the template|the starter) again|new `request_id`)/i', "{$template->key}: {$line}");
        }
    }
});

test('docs and decks can still be published where templates are not released', function (string $key) {
    expect(app(TemplateCatalog::class)->find($key)->skill)
        ->toContain('templates are not available in this workspace')
        ->toContain('publish it once with `deploy_artifact`');
})->with(['doc-starter', 'deck-starter']);
