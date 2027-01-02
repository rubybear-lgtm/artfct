<?php

use App\Contracts\ArtifactContentSource;
use App\Contracts\ArtifactDirectory;
use App\Enums\TeamRole;
use App\Models\ReviewSignoff;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\HttpArtifactContentSource;
use App\Services\Reviews\ArtifactSnapshot;
use App\Services\Reviews\ReviewActor;
use App\Services\Reviews\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * RUB-719: "Changes since vN" on the review page. The baseline is the version
 * the signed-in reviewer last acted on. Access is the review page's own.
 */

const RV_ARTIFACT_ID = 'rvv0000000a1b';
const RV_V1_HTML = '<h1>Rollout plan</h1><p>Revenue grew 12% in Q3.</p>';
const RV_V2_HTML = '<h1>Rollout plan</h1><p>Revenue grew 18% in Q3 and Q4.</p>';

/** The directory's view of the artifact at $currentVersion, with versions 1 to $currentVersion. */
function rvSeedDirectory(Team $team, int $currentVersion): void
{
    $directory = app(ArtifactDirectory::class);
    $directory->seedArtifact([
        'id' => RV_ARTIFACT_ID,
        'org_id' => $team->slug,
        'user_id' => 1,
        'title' => 'Rollout plan',
        'content_hash' => md5((string) $currentVersion),
        'created_at' => now()->subDay()->toIso8601String(),
        'revoked_at' => null,
        'provenance' => ['agent' => 'cursor', 'repo_url' => null, 'commit_sha' => null],
    ]);
    $directory->seedVersions(RV_ARTIFACT_ID, collect(range(1, $currentVersion))
        ->map(fn (int $version): array => ['version' => $version, 'created_at' => now()->subHours(3 - $version)->toIso8601String()])
        ->all(), $currentVersion);
}

function rvPageUrl(): string
{
    return route('artifacts.review', ['artifactId' => RV_ARTIFACT_ID]);
}

beforeEach(function () {
    config(['services.worker.base_url' => 'https://worker.test']);
    configureSigning(testSigningKey());
    configureArtifactLinks();
    $this->team = Team::factory()->create();
    rvSeedDirectory($this->team, 1);
    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, RV_V1_HTML, version: 1);
});

test('a reviewer who approved v1 sees the words added and removed since v1', function () {
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-1',
    );
    $this->actingAs($reviewer)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();

    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, RV_V2_HTML, version: 2);
    rvSeedDirectory($this->team, 2);

    $diff = $this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff'];

    expect($diff['from'])->toBe(1)
        ->and($diff['to'])->toBe(2)
        ->and($diff['status'])->toBe('changed');
    expect(collect($diff['segments'])->where('op', 'removed')->pluck('text')->all())->toContain('12%');
    expect(collect($diff['segments'])->where('op', 'added')->pluck('text')->all())->toContain('18%');
});

test('a reviewer who has not acted yet is diffed from the version the review started on', function () {
    $starter = memberOfTeam($this->team, TeamRole::Member);
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($starter->id, "user:{$starter->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-2',
    );
    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, RV_V2_HTML, version: 2);
    rvSeedDirectory($this->team, 2);

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff']['from'])->toBe(1);
});

test('a reviewer already on the current version has no diff to show', function () {
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-3',
    );
    $this->actingAs($reviewer)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();
    expect(ReviewSignoff::query()->where('user_id', $reviewer->id)->where('version', 1)->exists())->toBeTrue();

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff'])->toBeNull();
});

test('another member sign-off on v2 does not move this reviewer baseline', function () {
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    $other = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-4',
    );
    $this->actingAs($reviewer)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();

    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, RV_V2_HTML, version: 2);
    rvSeedDirectory($this->team, 2);
    $this->actingAs($other)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();
    expect(ReviewSignoff::query()->where('user_id', $other->id)->where('version', 2)->exists())->toBeTrue();

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff']['from'])->toBe(1);
});

test('the diff compares the body text only, so a changed title is not reported as a page change', function () {
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-8',
    );
    $this->actingAs($reviewer)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();
    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, '<!doctype html><html><head><title>Old name</title></head><body><p>Same body.</p></body></html>', version: 1);
    app(ArtifactContentSource::class)->seed($this->team->slug, RV_ARTIFACT_ID, '<!doctype html><html><head><title>New name</title></head><body><p>Same body.</p></body></html>', version: 2);
    rvSeedDirectory($this->team, 2);

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff']['status'])->toBe('unchanged');
});

test('a page over the size bound is reported too large without diffing it', function () {
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-5',
    );
    configureOrgJwt();
    $huge = '<p>'.str_repeat('word ', 250_000).'</p>';
    rvSeedDirectory($this->team, 2);
    useWorkerClientWithVersions(2, $huge, [1 => RV_V1_HTML]);

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff'])->toBe(['from' => 1, 'to' => 2, 'status' => 'too_large', 'segments' => []]);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/source'));
});

test('the diff reads the past version through the real Worker client and shows the change', function () {
    configureOrgJwt();
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-6',
    );
    $this->actingAs($reviewer)->post(route('artifacts.review.approve', ['artifactId' => RV_ARTIFACT_ID]))->assertRedirect();
    rvSeedDirectory($this->team, 2);
    useWorkerClientWithVersions(2, RV_V2_HTML, [1 => RV_V1_HTML]);

    $diff = $this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff'];

    expect($diff['status'])->toBe('changed');
    expect(collect($diff['segments'])->where('op', 'removed')->pluck('text')->all())->toContain('12%');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/source?version=1'));
});

test('a past version the Worker cannot return says so, and the page still loads', function (int $status) {
    configureOrgJwt();
    $reviewer = memberOfTeam($this->team, TeamRole::Member);
    app(ReviewService::class)->start(
        $this->team,
        new ReviewActor($reviewer->id, "user:{$reviewer->id}"),
        new ArtifactSnapshot(RV_ARTIFACT_ID, 1, 'Rollout plan'),
        'Ready?',
        ['Claude seat'],
        'rv-start-7',
    );
    rvSeedDirectory($this->team, 2);
    useWorkerClientWithVersions(2, RV_V2_HTML, [], $status);

    expect($this->actingAs($reviewer)->get(rvPageUrl())->assertOk()->viewData('page')['props']['versionDiff'])->toBe(['from' => 1, 'to' => 2, 'status' => 'unavailable', 'segments' => []]);
})->with([[404], [500]]);

test('a signed-in user outside the team never reaches the diff or the Worker version read', function () {
    $outsider = User::factory()->create();
    configureOrgJwt();
    useWorkerClientWithVersions(2, RV_V2_HTML, [1 => RV_V1_HTML]);

    $this->actingAs($outsider)->get(rvPageUrl())->assertNotFound();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/source'));
});

/**
 * Binds the real Worker client to Http::fake: the current content at $currentVersion,
 * and the source route answering $versions (version => html), or $failStatus for any version.
 *
 * @param  array<int, string>  $versions
 */
function useWorkerClientWithVersions(int $currentVersion, string $currentHtml, array $versions, ?int $failStatus = null): void
{
    app()->instance(ArtifactContentSource::class, new HttpArtifactContentSource('https://worker.test'));

    Http::fake(function ($request) use ($currentVersion, $currentHtml, $versions, $failStatus) {
        if (str_contains($request->url(), '/source')) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $version = (int) ($query['version'] ?? 0);

            if ($failStatus !== null) {
                return Http::response(['error' => ['code' => 'upstream']], $failStatus);
            }

            return isset($versions[$version])
                ? Http::response(['id' => RV_ARTIFACT_ID, 'version' => $version, 'content' => $versions[$version]], 200)
                : Http::response(['error' => ['code' => 'version_not_found']], 404);
        }

        return Http::response([
            'id' => RV_ARTIFACT_ID,
            'version' => $currentVersion,
            'content' => $currentHtml,
            'content_type' => 'text/html',
            'entrypoint' => 'index.html',
            'sharing' => 'team',
            'owner_user_id' => '1',
            'tier' => 'secure',
            'provenance' => ['agent' => null, 'repo_url' => null, 'commit_sha' => null],
        ], 200);
    });
}
