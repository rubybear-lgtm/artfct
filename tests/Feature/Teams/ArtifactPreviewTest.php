<?php

use App\Contracts\ArtifactContentSource;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Services\Artifacts\ArtifactAccessLink;
use App\Services\Artifacts\HttpArtifactContentSource;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * The exact policy every preview outcome must carry: no scripts, no external
 * resources, and no parent navigation; the document also cannot keep the
 * app's origin. The `sandbox` directive is what makes the page inert even on
 * a direct navigation, not only inside the app's iframe.
 */
const ARTIFACT_PREVIEW_CSP = "default-src 'none'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:; base-uri 'none'; form-action 'none'; sandbox; frame-ancestors 'self'";

function artifactPreviewUrl(Team|string $team, string $artifactId): string
{
    return route('teams.artifacts.preview', [
        'team' => $team instanceof Team ? $team->slug : $team,
        'artifactId' => $artifactId,
    ]);
}

function assertArtifactPreviewHeaders(TestResponse $response, string $cacheControl = 'max-age=120, private'): void
{
    $response
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        // Symfony alphabetizes Cache-Control directives. A found artifact is
        // cacheable by the viewer's browser alone; refusals are `no-store`.
        ->assertHeader('Cache-Control', $cacheControl)
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Content-Security-Policy', ARTIFACT_PREVIEW_CSP);
}

test('a_guest_is_redirected_to_sign_in', function () {
    $team = Team::factory()->create();

    test()
        ->get(artifactPreviewUrl($team, 'artifact-1'))
        ->assertRedirect(route('login'));
});

test('every_team_role_may_preview_the_artifact_inertly', function (TeamRole $role) {
    $team = Team::factory()->create(['slug' => 'test-org']);
    $user = memberOfTeam($team, $role);

    app(ArtifactContentSource::class)->seed($team->slug, 'artifact-1', '<!doctype html><h1>Inert</h1>');

    $response = test()->actingAs($user)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertOk()->assertSee('<!doctype html><h1>Inert</h1>', false);
    assertArtifactPreviewHeaders($response);
})->with([TeamRole::Member, TeamRole::Viewer, TeamRole::Admin]);

/**
 * The real HTTP source, both tiers: the preview asks the org-scoped content
 * endpoint with the org credential and renders whatever bytes it stores.
 */
test('the_real_source_previews_public_and_secure_tiers_with_the_org_credential', function (string $tier) {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());

    $team = Team::factory()->create(['slug' => 'tier-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';
    $html = "<!doctype html><h1>{$tier}</h1>";

    Http::fake(['worker.test/*' => Http::response([
        'content' => $html,
        'tier' => $tier,
        // The content contract always carries the sharing level; `secure`
        // maps to the `team` level. Without it the preview fails closed.
        'sharing' => $tier === 'public' ? 'public' : 'team',
    ], 200)]);

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()->assertSee($html, false);
    assertArtifactPreviewHeaders($response);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), "/v1/orgs/tier-org/artifacts/{$artifactId}/content")
        && str_starts_with((string) ($request->header('Authorization')[0] ?? ''), 'Bearer '));
})->with(['public', 'secure']);

test('the_real_source_renders_markdown_previews_as_styled_html', function () {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());

    $team = Team::factory()->create(['slug' => 'markdown-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';
    $markdown = <<<'MD'
        # Guidance

        - first
        - second

        | Name | Owner |
        | --- | --- |
        | Preview | Lin |

        ~~retired~~

        - [x] done
        - [ ] todo

        ```php
        echo "styled";
        ```
        MD;

    Http::fake(['worker.test/*' => Http::response([
        'content' => $markdown,
        'content_type' => 'text/markdown; charset=utf-8',
        'entrypoint' => 'README.md',
        'version' => 1,
        'sharing' => 'team',
        'tier' => 'secure',
    ], 200)]);

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()
        ->assertSee('<h1 id="guidance">Guidance</h1>', false)
        ->assertSee('<ul>', false)
        ->assertSee('<table>', false)
        ->assertSee('<pre><code class="language-php">', false)
        ->assertSee('<del>retired</del>', false)
        ->assertSee('type="checkbox"', false)
        ->assertDontSee('# Guidance', false)
        ->assertDontSee('```php', false);
    assertArtifactPreviewHeaders($response);

    $expectedEtag = 'W/"'.hash('sha256', implode(':', [
        (string) $member->id,
        (string) $team->id,
        $artifactId,
        '1',
        (string) $response->getContent(),
    ])).'"';
    $response->assertHeader('ETag', $expectedEtag);
});

test('html_content_with_a_markdown_entrypoint_is_served_byte_identically', function () {
    $team = Team::factory()->create(['slug' => 'html-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';
    $html = "<!doctype html>\n<html><body><h1>Already rendered</h1></body></html>\n";

    app(ArtifactContentSource::class)->seed($team->slug, $artifactId, $html, entrypoint: 'README.md', contentType: 'text/html');

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()->assertContent($html);
    assertArtifactPreviewHeaders($response);
});

test('a_markdown_entrypoint_fallback_renders_a_full_document', function () {
    $team = Team::factory()->create(['slug' => 'fallback-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';
    $markdown = "# Fallback\n\nRendered from a `.markdown` path.";

    app(ArtifactContentSource::class)->seed($team->slug, $artifactId, $markdown, entrypoint: 'docs/Guide.MarkDown', contentType: 'application/octet-stream');

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()
        ->assertSee('<!doctype html>', false)
        ->assertSee('<h1 id="fallback">Fallback</h1>', false)
        ->assertDontSee('# Fallback', false);
    assertArtifactPreviewHeaders($response);
});

test('an_oversized_markdown_render_is_a_generic_503', function () {
    $team = Team::factory()->create(['slug' => 'large-markdown-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';

    app(ArtifactContentSource::class)->seed(
        $team->slug,
        $artifactId,
        str_repeat("# Heading\n", 200_000),
        entrypoint: 'README.md',
        contentType: 'text/markdown',
    );

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertStatus(503)->assertSee('Preview unavailable');
    assertArtifactPreviewHeaders($response, 'no-store, private');
    expect($response->getContent())
        ->not->toContain('Markdown input exceeds')
        ->not->toContain($artifactId);
});

test('hostile_markdown_is_sanitized_while_code_block_script_examples_survive', function () {
    $team = Team::factory()->create(['slug' => 'hostile-markdown-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';
    $markdown = <<<'MD'
        # Security Check

        <script>alert("xss")</script>
        <img src=x onerror=alert(1)>
        [bad](javascript:alert(1))

        ```html
        <script>console.log("example")</script>
        ```
        MD;

    app(ArtifactContentSource::class)->seed($team->slug, $artifactId, $markdown, entrypoint: 'README.md', contentType: 'text/markdown');

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()
        ->assertSee('<h1 id="security-check">Security Check</h1>', false)
        ->assertSee('&lt;script&gt;console.log("example")&lt;/script&gt;', false);
    assertArtifactPreviewHeaders($response);

    expect($response->getContent())
        ->not->toContain('<script')
        ->not->toContain('onerror=')
        ->not->toContain('javascript:');
});

test('null_content_type_with_a_markdown_entrypoint_renders_markdown', function () {
    $team = Team::factory()->create(['slug' => 'null-ctype-markdown-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'facefeedfacefeedfacefeedfacefeed';

    app(ArtifactContentSource::class)->seed($team->slug, $artifactId, "# Null Content Type\n\nBody.", entrypoint: 'README.md', contentType: null);

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertOk()
        ->assertSee('<h1 id="null-content-type">Null Content Type</h1>', false)
        ->assertDontSee('# Null Content Type', false);
    assertArtifactPreviewHeaders($response);
});

/**
 * A preview is not an Open: it authorizes the viewer and reads the content
 * server-side, so it works even when the environment has no signing secret
 * and every other artifact link can only 503.
 */
test('a_preview_needs_no_artifact_signing_secret', function () {
    config(['services.artifact_access.token_secret' => null]);
    expect(ArtifactAccessLink::default()->configured())->toBeFalse();

    $team = Team::factory()->create(['slug' => 'test-org']);
    $member = memberOfTeam($team, TeamRole::Member);

    app(ArtifactContentSource::class)->seed($team->slug, 'artifact-1', '<h1>Secure and shown</h1>');

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertOk()->assertSee('<h1>Secure and shown</h1>', false);
    assertArtifactPreviewHeaders($response);
});

test('team_role_ignores_a_pivot_hydrated_for_another_user', function () {
    $team = Team::factory()->create(['slug' => 'pivot-guard-org']);
    $admin = memberOfTeam($team, TeamRole::Admin);
    $member = memberOfTeam($team, TeamRole::Member);

    $teamFromAdmin = $admin->teams()->where('teams.id', $team->id)->firstOrFail();

    expect($admin->teamRole($teamFromAdmin))->toBe(TeamRole::Admin)
        ->and($member->teamRole($teamFromAdmin))->toBe(TeamRole::Member)
        ->and($member->isAdminOf($teamFromAdmin))->toBeFalse();
});

test('a_non_member_is_refused_before_the_worker_is_called', function () {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());
    Http::fake(['worker.test/*' => Http::response(['content' => '<h1>foreign</h1>', 'tier' => 'secure'], 200)]);

    $team = Team::factory()->create(['slug' => 'foreign-org']);
    $outsider = User::factory()->create();

    $response = test()->actingAs($outsider)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertNotFound()->assertSee('Preview unavailable');
    assertArtifactPreviewHeaders($response, 'no-store, private');
    Http::assertNothingSent();
});

test('an_unknown_team_reads_the_same_as_a_foreign_one', function () {
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());
    Http::fake(['worker.test/*' => Http::response(['content' => '<h1>never reached</h1>'], 200)]);

    $response = test()->actingAs(User::factory()->create())->get(artifactPreviewUrl('ghost-org', 'artifact-1'));

    $response->assertNotFound()->assertSee('Preview unavailable');
    assertArtifactPreviewHeaders($response, 'no-store, private');
    Http::assertNothingSent();
});

/**
 * The real HTTP source is bound on purpose: a 404 from the Worker is the
 * contract that covers both a revoked artifact and one that never existed in
 * this org, and the response must not tell the two apart or echo the id.
 */
test('a_missing_or_revoked_artifact_is_a_generic_404', function () {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());
    Http::fake(['worker.test/*' => Http::response(['error' => ['code' => 'artifact_not_found']], 404)]);

    $team = Team::factory()->create(['slug' => 'test-org']);
    $member = memberOfTeam($team, TeamRole::Member);
    $artifactId = 'deadbeefdeadbeefdeadbeefdeadbeef';

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, $artifactId));

    $response->assertNotFound();
    assertArtifactPreviewHeaders($response, 'no-store, private');
    expect($response->getContent())
        ->not->toContain($artifactId)
        ->not->toContain('artifact_not_found');

    Http::assertSent(fn ($request): bool => str_contains(
        $request->url(),
        "/v1/orgs/test-org/artifacts/{$artifactId}/content",
    ));
});

/**
 * The in-memory source keys by org, so an artifact seeded for another team
 * misses here exactly as a revoked one would.
 */
test('an_artifact_from_another_org_is_a_generic_404', function () {
    $team = Team::factory()->create(['slug' => 'team-a']);
    $other = Team::factory()->create(['slug' => 'team-b']);
    $member = memberOfTeam($team, TeamRole::Member);

    app(ArtifactContentSource::class)->seed($other->slug, 'artifact-1', '<h1>another org</h1>');

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertNotFound();
    assertArtifactPreviewHeaders($response, 'no-store, private');
    expect($response->getContent())->not->toContain('another org');
});

test('a_worker_connection_failure_is_a_generic_503', function () {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());
    Http::fake(fn () => throw new ConnectionException('Connection refused'));

    $team = Team::factory()->create(['slug' => 'test-org']);
    $member = memberOfTeam($team, TeamRole::Member);

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertStatus(503);
    assertArtifactPreviewHeaders($response, 'no-store, private');
    expect($response->getContent())
        ->not->toContain('Connection refused')
        ->not->toContain('artifact-1');
});

test('an_upstream_failure_is_a_generic_503', function () {
    configureOrgJwt();
    config(['services.worker.base_url' => 'https://worker.test']);
    app()->instance(ArtifactContentSource::class, HttpArtifactContentSource::default());
    Http::fake([
        'worker.test/*' => Http::response(['error' => ['code' => 'internal_error', 'message' => 'worker exploded']], 500),
    ]);

    $team = Team::factory()->create(['slug' => 'test-org']);
    $member = memberOfTeam($team, TeamRole::Member);

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, 'artifact-1'));

    $response->assertStatus(503);
    assertArtifactPreviewHeaders($response, 'no-store, private');
    expect($response->getContent())
        ->not->toContain('internal_error')
        ->not->toContain('worker exploded')
        ->not->toContain('artifact-1');
});

test('an unchanged preview revalidates without sending its body', function () {
    $team = Team::factory()->create();
    $member = memberOfTeam($team, TeamRole::Member);
    app(ArtifactContentSource::class)->seed($team->slug, 'artifact-1', '<h1>Cached</h1>');
    $url = artifactPreviewUrl($team, 'artifact-1');

    $first = test()->actingAs($member)->get($url)->assertOk();
    expect($first->headers->get('Server-Timing'))->toMatch('/^artifact_fetch;dur=[0-9]+\.[0-9]{2}$/');
    $etag = $first->headers->get('ETag');
    expect($etag)->not->toBeNull();

    $response = test()->get($url, ['If-None-Match' => $etag])->assertStatus(304);
    expect($response->getContent())->toBe('');
    $response->assertHeader('ETag', $etag)
        ->assertHeader('Cache-Control', 'max-age=120, private')
        ->assertHeader('Content-Security-Policy', ARTIFACT_PREVIEW_CSP);
});

test('a changed preview returns the new body and validator', function () {
    $team = Team::factory()->create();
    $member = memberOfTeam($team, TeamRole::Member);
    $content = app(ArtifactContentSource::class);
    $content->seed($team->slug, 'artifact-1', '<h1>Before</h1>');
    $url = artifactPreviewUrl($team, 'artifact-1');
    $etag = test()->actingAs($member)->get($url)->headers->get('ETag');

    $content->seed($team->slug, 'artifact-1', '<h1>After</h1>', version: 2);
    $response = test()->get($url, ['If-None-Match' => $etag])->assertOk()->assertSee('<h1>After</h1>', false);
    expect($response->headers->get('ETag'))->not->toBe($etag);
});

test('a preview validator never bypasses current visibility or membership', function () {
    $team = Team::factory()->create();
    $member = memberOfTeam($team, TeamRole::Member);
    $content = app(ArtifactContentSource::class);
    $content->seed($team->slug, 'artifact-1', '<h1>Team content</h1>');
    $url = artifactPreviewUrl($team, 'artifact-1');
    $etag = test()->actingAs($member)->get($url)->headers->get('ETag');

    $content->seed($team->slug, 'artifact-1', '<h1>Team content</h1>', sharing: 'private', ownerUserId: 'other-user');
    test()->get($url, ['If-None-Match' => $etag])->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');

    $content->seed($team->slug, 'artifact-1', '<h1>Team content</h1>');
    $team->memberships()->where('user_id', $member->id)->delete();
    test()->get($url, ['If-None-Match' => $etag])->assertNotFound();
});

test('preview validators are scoped to the signed in viewer', function () {
    $team = Team::factory()->create();
    $firstMember = memberOfTeam($team, TeamRole::Member);
    $secondMember = memberOfTeam($team, TeamRole::Member);
    app(ArtifactContentSource::class)->seed($team->slug, 'artifact-1', '<h1>Team content</h1>');
    $url = artifactPreviewUrl($team, 'artifact-1');
    $etag = test()->actingAs($firstMember)->get($url)->headers->get('ETag');

    test()->actingAs($secondMember)->get($url, ['If-None-Match' => $etag])->assertOk();
});

test('a mismatched version url cannot cache the current body under another version', function () {
    $team = Team::factory()->create();
    $member = memberOfTeam($team, TeamRole::Member);
    app(ArtifactContentSource::class)->seed($team->slug, 'artifact-1', '<h1>Current</h1>', version: 2);
    $url = artifactPreviewUrl($team, 'artifact-1');

    test()->actingAs($member)->get($url.'?v=2')->assertOk()->assertHeader('Cache-Control', 'max-age=120, private');
    test()->get($url.'?v=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    test()->get($url.'?v=3')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

test('preview_strips_script_tags_while_keeping_sandbox_csp_and_markup', function () {
    $team = Team::factory()->create();
    $member = memberOfTeam($team, TeamRole::Member);
    app(ArtifactContentSource::class)->seed(
        $team->slug,
        'artifact-scripted',
        '<!doctype html><html><body><h1>Safe title</h1><script>console.log("x")</script><script src="https://cdn.example.com/a.js"></script></body></html>',
    );

    $response = test()->actingAs($member)->get(artifactPreviewUrl($team, 'artifact-scripted'));

    $response->assertOk()
        ->assertSee('<h1>Safe title</h1>', false);
    assertArtifactPreviewHeaders($response);

    expect($response->getContent())->not->toContain('<script');
});
