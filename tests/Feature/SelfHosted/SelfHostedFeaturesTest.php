<?php

use App\Enums\FeatureReleaseState;
use App\Models\FeatureRelease;
use App\Models\Team;
use App\Services\FeatureFlags;
use Illuminate\Support\Facades\Http;

/** @return array<string, array{self_hosted?: bool}> */
function featureRegistryWith(?string $setting): array
{
    $name = 'ARTFCT_ARTIFACT_DB_ENABLED';
    $previous = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
    $write = function (?string $server, ?string $env, string|false $process) use ($name): void {
        unset($_SERVER[$name], $_ENV[$name]);
        $_SERVER += array_filter([$name => $server], is_string(...));
        $_ENV += array_filter([$name => $env], is_string(...));
        putenv($process === false ? $name : "$name=$process");
    };

    $write($setting, $setting, $setting ?? false);

    try {
        return (require config_path('features.php'))['registry'];
    } finally {
        $write(...$previous);
    }
}

test('one setting turns artifact data on for every self-hosted team', function (?string $setting, bool $enabled) {
    config(['artfct.self_hosted' => true, 'features.registry' => featureRegistryWith($setting)]);

    expect(app(FeatureFlags::class)->enabled('artifact-db', Team::factory()->create()))->toBe($enabled)
        ->and(app(FeatureFlags::class)->enabled('artifact-db', Team::factory()->create()))->toBe($enabled);
})->with([
    'unset' => [null, false],
    'empty' => ['', false],
    'false' => ['false', false],
    'the hosted per-team rollout' => ['orgs', false],
    'true' => ['true', true],
    'on, in capitals' => ['ON', true],
    '1' => ['1', true],
    'all' => ['all', true],
]);

test('features without a self-hosted setting stay off, whatever the release table says', function () {
    config(['artfct.self_hosted' => true, 'features.registry' => featureRegistryWith('true')]);
    FeatureRelease::factory()->create(['key' => 'artifact-templates', 'state' => FeatureReleaseState::Released]);

    expect(app(FeatureFlags::class)->enabled('artifact-templates', Team::factory()->create()))->toBeFalse();
});

test('hosted Artfct ignores the setting and follows the release', function () {
    config(['artfct.self_hosted' => false, 'features.registry' => featureRegistryWith('true')]);
    $team = Team::factory()->create();

    expect(app(FeatureFlags::class)->enabled('artifact-db', $team))->toBeFalse();

    FeatureRelease::factory()->create(['key' => 'artifact-db', 'state' => FeatureReleaseState::Released]);
    app(FeatureFlags::class)->flush();

    expect(app(FeatureFlags::class)->enabled('artifact-db', $team))->toBeTrue();
});

test('the rollout command never turns a self-hosted team off in the engine', function () {
    config(['artfct.self_hosted' => true, 'services.worker.base_url' => 'https://worker.test', 'services.worker.limits_write_secret' => 'secret']);
    Team::factory()->create();
    Http::fake();

    $this->artisan('artifact-db:sync-rollout')->assertSuccessful();

    Http::assertNothingSent();
});
