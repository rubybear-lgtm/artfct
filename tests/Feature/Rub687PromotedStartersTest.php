<?php

use App\Enums\FeatureReleaseState;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\FeatureFlags;
use App\Services\Templates\TemplateCatalog;
use App\Services\Templates\TemplateListing;

const PROMOTED_STARTERS = [
    'doc-starter' => 'skills/artfct-team-doc/assets/doc-starter',
    'one-pager-starter' => 'skills/artfct-team-doc/assets/one-pager-starter',
    'deck-starter' => 'skills/presentation/assets/deck-starter',
    'flier-starter' => 'skills/artfct-team-doc/assets/flier-starter',
    'email-template' => 'skills/artfct-team-doc/assets/email-template',
    'post-starter' => 'skills/artfct-context-post/assets/post-starter',
];

test('every shipped template including all 6 promoted starters passes TemplateCatalog validation and declares content_kept_in', function () {
    $catalog = TemplateCatalog::default();
    $keys = $catalog->keys();

    foreach (array_keys(PROMOTED_STARTERS) as $key) {
        expect($keys)->toContain($key);
    }

    foreach ($keys as $key) {
        expect($catalog->validate($key))->toBe([], "Template [{$key}] must pass validation");
        $definition = $catalog->find($key);
        expect($definition)->not->toBeNull()
            ->and($definition->contentKeptIn)->not->toBeEmpty();
    }

    $postStarter = $catalog->find('post-starter');
    expect($postStarter?->requires)->toBe(['artifact-db'])
        ->and($postStarter?->db)->toBeArray()
        ->and(array_keys($postStarter?->db['collections'] ?? []))->toBe(['post', 'post.reads'])
        ->and($postStarter?->contentKeptIn)->toBe(['database' => ['post', 'post.reads'], 'files' => ['index.html']]);

    $onePagerStarter = $catalog->find('one-pager-starter');
    expect($onePagerStarter?->requires)->toBe(['artifact-db'])
        ->and($onePagerStarter?->db)->toBeArray()
        ->and(array_keys($onePagerStarter?->db['collections'] ?? []))->toBe(['tweaks'])
        ->and($onePagerStarter?->contentKeptIn)->toBe(['database' => ['tweaks'], 'files' => ['index.html', 'tweaks.json']]);

    expect(file_get_contents(resource_path('templates/deck-starter/skill/SKILL.md')))
        ->toBe(file_get_contents(base_path('skills/presentation/SKILL.md')))
        ->and(file_get_contents(resource_path('templates/deck-starter/files/SKILL.md')))
        ->toBe(file_get_contents(base_path('skills/presentation/SKILL.md')));
});

test('promoted starter files stay byte-for-byte synced with skills/ assets', function (string $key, string $sourceDir) {
    foreach (glob(base_path("{$sourceDir}/*")) ?: [] as $file) {
        if (! is_file($file)) {
            continue;
        }
        $name = basename($file);
        $promoted = resource_path("templates/{$key}/files/{$name}");
        expect(is_file($promoted))->toBeTrue("Missing {$promoted}")
            ->and(file_get_contents($promoted))->toBe(file_get_contents($file), "Drift in {$key}/files/{$name}");
    }
})->with(array_map(fn (string $key, string $dir): array => [$key, $dir], array_keys(PROMOTED_STARTERS), PROMOTED_STARTERS));

test('TemplateListing and get_guidance(intent) include content_kept_in metadata', function () {
    FeatureRelease::factory()->create([
        'key' => 'artifact-templates',
        'state' => FeatureReleaseState::Released,
    ]);

    $team = Team::factory()->create();
    $summaries = TemplateListing::summaries(TemplateCatalog::default(), app(FeatureFlags::class), $team);

    foreach ($summaries as $summary) {
        expect($summary)->toHaveKey('content_kept_in')
            ->and($summary['content_kept_in'])->not->toBeEmpty();
    }

    $token = remoteMcpToken($team);
    $response = test()->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'get_guidance', 'arguments' => ['intent' => 'doc']],
    ])->assertOk()->assertJsonPath('result.isError', false);

    $templates = collect($response->json('result.structuredContent.templates'));
    $docStarter = $templates->firstWhere('key', 'doc-starter');
    expect($docStarter)->not->toBeNull()
        ->and($docStarter['content_kept_in'])->toBe('html');
});

test('TemplateCatalog rejects a template that omits content_kept_in', function () {
    $tmp = sys_get_temp_dir().'/artfct-tpl-test-'.uniqid();
    mkdir("{$tmp}/bad/files", 0755, true);
    mkdir("{$tmp}/bad/skill", 0755, true);
    file_put_contents("{$tmp}/bad/files/index.html", '<!doctype html><html><body>Hi</body></html>');
    file_put_contents("{$tmp}/bad/skill/SKILL.md", '# Skill');
    file_put_contents("{$tmp}/bad/files/SKILL.md", '# Skill');
    file_put_contents("{$tmp}/bad/template.json", json_encode([
        'key' => 'bad',
        'version' => 1,
        'title' => 'Bad',
        'description' => 'Missing content_kept_in',
        'artifact_type' => 'document',
        'entrypoint' => 'index.html',
        'sharing' => 'team',
        'edit_access' => 'edit',
        'requires' => [],
    ]));

    $errors = (new TemplateCatalog($tmp))->validate('bad');
    expect(implode(' ', $errors))->toContain('content_kept_in');
});
