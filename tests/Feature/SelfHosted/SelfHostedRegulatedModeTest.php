<?php

use App\Enums\AuditEventType;
use App\Enums\TeamRole;
use App\Models\ArtifactIndexEntry;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\OperatorSuppressionCase;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\PostHogAnalytics;
use App\Services\Artifacts\ArtifactAccessLink;
use App\Services\Artifacts\ArtifactPublish;
use App\Services\Artifacts\ArtifactPublisher;
use App\Services\Artifacts\PublishFailedException;
use App\Services\Auth\OrgJwtService;
use App\Services\Identity\ScimProvisioningService;
use App\Services\Operator\OperatorAuditLogger;
use App\Services\Operator\SuppressionCaseService;
use App\Services\Sharing\OrgSettingsWriter;
use App\Support\SelfHosted;
use App\Support\StaffAccess;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

test('self-hosted mode disables /ops routes even for staff on loopback', function () {
    $staff = User::factory()->create(['staff_at' => now()]);

    // Control proof: with self_hosted=false, staff can reach /ops on loopback/test.
    config(['artfct.self_hosted' => false]);
    expect(StaffAccess::allows($staff))->toBeTrue();
    $this->actingAs($staff)
        ->withSession([StaffAccess::SESSION_KEY => ['user_id' => $staff->id, 'at' => now()->timestamp]])
        ->get('http://127.0.0.1/ops')
        ->assertOk();

    // Positive proof: with self_hosted=true, /ops returns ordinary 404.
    config(['artfct.self_hosted' => true]);
    expect(StaffAccess::allows($staff))->toBeFalse();
    $this->actingAs($staff)
        ->withSession([StaffAccess::SESSION_KEY => ['user_id' => $staff->id, 'at' => now()->timestamp]])
        ->get('http://127.0.0.1/ops')
        ->assertNotFound();
    $this->actingAs($staff)
        ->withSession([StaffAccess::SESSION_KEY => ['user_id' => $staff->id, 'at' => now()->timestamp]])
        ->get('http://127.0.0.1/ops/health')
        ->assertNotFound();
});

test('self-hosted mode blocks OperatorSuppressionCase creation and suppression', function () {
    $caseManager = User::factory()->create([
        'staff_at' => now(),
        'case_manager_at' => now(),
    ]);
    $team = Team::factory()->create();

    config(['artfct.self_hosted' => true]);

    expect(fn () => OperatorSuppressionCase::create([
        'team_id' => $team->id,
        'category' => OperatorSuppressionCase::CATEGORY_LEGAL_REQUEST,
        'reference' => 'TICKET-1',
        'created_by_user_id' => $caseManager->id,
        'expires_at' => now()->addDays(7),
    ]))->toThrow(LogicException::class);

    expect(fn () => app(SuppressionCaseService::class)->create(
        $caseManager,
        $team,
        OperatorSuppressionCase::CATEGORY_LEGAL_REQUEST,
        'TICKET-2',
        now()->addDays(7),
    ))->toThrow(DomainException::class);

    $row = app(OperatorAuditLogger::class)->record(
        AuditEventType::OperatorTenantViewed,
        $caseManager,
        $team,
        "team:{$team->slug}",
        '127.0.0.1',
        'pest',
    );
    expect($row->suppression_case_id)->toBeNull();
});

test('self-hosted and regulated mode strip PostHog from HTML and load only fonts this app serves', function () {
    config([
        'analytics.enabled' => true,
        'analytics.api_key' => 'phc_test_key',
        'analytics.host' => 'https://us.i.posthog.com',
        'artfct.self_hosted' => false,
        'artfct.regulated_mode' => false,
    ]);

    expect(app(PostHogAnalytics::class)->enabled())->toBeTrue();

    config(['artfct.self_hosted' => true]);
    expect(app(PostHogAnalytics::class)->enabled())->toBeFalse();

    $homeHtml = $this->get('/')->assertOk()->getContent();
    expect($homeHtml)
        ->toContain('font-family: "Manrope"')
        ->not->toContain('fonts.bunny.net')
        ->not->toContain('phc_test_key')
        ->not->toContain('us.i.posthog.com');

    foreach (['/setup', '/login'] as $path) {
        $html = $this->get($path)->assertOk()->getContent();
        preg_match_all('/url\("([^"]+)"\)/', $html, $fontUrls);
        expect($fontUrls[1])->not->toBeEmpty()->each->toStartWith('/build/assets/');
        expect($html)
            ->not->toContain('fonts.bunny.net')
            ->not->toContain('phc_test_key');
        DB::table('self_hosted_setups')->insertOrIgnore(['id' => 1, 'completed_at' => now()]);
    }

    config(['artfct.self_hosted' => false, 'artfct.regulated_mode' => true]);
    expect(app(PostHogAnalytics::class)->enabled())->toBeFalse();
    $regHtml = $this->get('/login')->assertOk()->getContent();
    expect($regHtml)
        ->not->toContain('fonts.bunny.net')
        ->not->toContain('phc_test_key');
});

test('regulated mode locks public sharing and external origins off', function () {
    $owner = User::factory()->create();
    $team = Team::factory()->create([
        'owner_user_id' => $owner->id,
        'public_sharing_allowed' => false,
        'external_origins_allowed' => false,
    ]);
    Membership::create([
        'team_id' => $team->id,
        'user_id' => $owner->id,
        'role' => TeamRole::Admin,
    ]);

    config(['artfct.regulated_mode' => true, 'services.worker.base_url' => 'https://worker.test']);

    $this->actingAs($owner)
        ->patch(route('teams.update', ['team' => $team->slug]), [
            'name' => $team->name,
            'public_sharing_allowed' => true,
        ])
        ->assertStatus(422);

    $this->actingAs($owner)
        ->patch(route('teams.update', ['team' => $team->slug]), [
            'name' => $team->name,
            'external_origins_allowed' => true,
        ])
        ->assertStatus(422);

    expect($team->fresh()->allowsPublicSharing())->toBeFalse();
    expect($team->fresh()->allowsExternalOrigins())->toBeFalse();

    $html = '<!doctype html><p>hi</p>';
    $command = new ArtifactPublish(
        team: $team->fresh(),
        actor: (string) $owner->id,
        credentialToken: 'fake-token',
        files: [
            'index.html' => [
                'path' => 'index.html',
                'bytes' => $html,
                'content_type' => 'text/html',
                'sha256' => hash('sha256', $html),
            ],
        ],
        entrypoint: 'index.html',
        startedAt: now()->timestamp,
        title: 'Test',
        titleProvided: true,
        description: 'Desc',
        descriptionProvided: true,
        sharing: 'public',
    );

    expect(fn () => app(ArtifactPublisher::class)->publish($command))
        ->toThrow(PublishFailedException::class, 'Public sharing is disabled');
});

test('regulated mode caps TTLs and enforces web session idle timeout', function () {
    config([
        'artfct.regulated_mode' => true,
        'artfct.session_idle_timeout_minutes' => null,
        'auth.mcp_session_ttl_minutes' => 20160,
        'auth.mcp_access_token_ttl_seconds' => 3600,
        'auth.mcp_refresh_token_ttl_days' => 30,
        'services.artifact_access.token_ttl_minutes' => 60,
    ]);

    expect(SelfHosted::sessionIdleTimeoutMinutes())->toBe(15);
    expect(SelfHosted::mcpSessionTtlMinutes())->toBe(480);
    expect(SelfHosted::mcpAccessTokenTtlSeconds())->toBe(900);
    expect(SelfHosted::mcpRefreshTokenTtlDays())->toBe(1);
    expect(SelfHosted::artifactTokenTtlMinutes())->toBe(15);
    expect(ArtifactAccessLink::default()->ttlMinutes())->toBe(15);

    $user = User::factory()->create();
    $team = Team::factory()->create(['owner_user_id' => $user->id]);
    Membership::create(['team_id' => $team->id, 'user_id' => $user->id, 'role' => TeamRole::Admin]);
    $user->forceFill(['current_team_id' => $team->id])->save();

    // Active within window succeeds.
    $this->actingAs($user)
        ->withSession(['last_activity_at' => now()->subMinutes(5)->getTimestamp()])
        ->get(route('teams.edit', ['team' => $team->slug]))
        ->assertOk();

    // The viewer polls by itself. The poll does not count as activity, and it
    // still ends the session once the timeout has passed.
    $lastActivity = now()->subMinutes(5)->getTimestamp();
    $poll = route('artifacts.freshness', ['artifactId' => 'abc123def4567']);
    $this->actingAs($user)
        ->withSession(['last_activity_at' => $lastActivity])
        ->getJson($poll)
        ->assertNotFound()
        ->assertSessionHas('last_activity_at', $lastActivity);
    $this->actingAs($user)
        ->withSession(['last_activity_at' => $lastActivity])
        ->get(route('teams.edit', ['team' => $team->slug]))
        ->assertSessionHas('last_activity_at', fn (int $at): bool => $at > $lastActivity);
    $this->actingAs($user)
        ->withSession(['last_activity_at' => now()->subMinutes(16)->getTimestamp()])
        ->getJson($poll)
        ->assertUnauthorized();

    // Stale past 15 minutes logs out and returns 401 for JSON.
    $this->actingAs($user)
        ->withSession(['last_activity_at' => now()->subMinutes(20)->getTimestamp()])
        ->getJson(route('teams.edit', ['team' => $team->slug]))
        ->assertUnauthorized();
});

test('scim deprovision revokes both org tokens and user artifact sessions', function () {
    config([
        'services.org_jwt.worker_base_url' => 'https://worker.test',
        'services.org_jwt.revocation_write_secret' => 'rev-secret',
    ]);

    $team = Team::factory()->create();
    $user = User::factory()->create();
    Membership::create(['team_id' => $team->id, 'user_id' => $user->id, 'role' => TeamRole::Member]);
    $user->externalIdentities()->create([
        'provider' => "scim:{$team->id}",
        'external_id' => 'ext-user-1',
        'email' => $user->email,
    ]);
    $token = OrgToken::factory()->create([
        'team_id' => $team->id,
        'user_id' => $user->id,
        'expires_at' => now()->addHour(),
    ]);

    $this->freezeSecond();
    $revokedJtis = [];
    $userEntry = null;
    $activeAtCutoff = null;
    Http::fake([
        'https://worker.test/v1/internal/revocations' => function (Request $request) use (&$revokedJtis, &$userEntry, &$activeAtCutoff, $user) {
            $revokedJtis[] = $request['jti'];
            if (str_starts_with($request['jti'], 'user:')) {
                $userEntry = $request->data();
                $activeAtCutoff = $user->fresh()->deactivated_at === null;
            }

            return Http::response(['revoked' => true], 200);
        },
    ]);

    $ok = app(ScimProvisioningService::class)->deprovision($team, 'ext-user-1');
    expect($ok)->toBeTrue();
    expect($revokedJtis)->toContain($token->jti, "user:{$user->id}");
    // A user who is still active when the cutoff is written could be issued a
    // link after it.
    expect($activeAtCutoff)->toBeFalse();
    // What the engine needs to tell what the user held from what they get if they
    // are added back.
    expect($userEntry)->toMatchArray([
        'revoked_at_unix' => now()->timestamp,
        'access_token_ttl_seconds' => 60 * 60,
        'expires_at_unix' => now()->addHour()->timestamp,
    ]);
});

test('scim deprovision fails closed when engine refuses user artifact session revocation', function () {
    config([
        'services.org_jwt.worker_base_url' => 'https://worker.test',
        'services.org_jwt.revocation_write_secret' => 'rev-secret',
    ]);

    $team = Team::factory()->create();
    $user2 = User::factory()->create();
    Membership::create(['team_id' => $team->id, 'user_id' => $user2->id, 'role' => TeamRole::Member]);
    $user2->externalIdentities()->create([
        'provider' => "scim:{$team->id}",
        'external_id' => 'ext-user-2',
        'email' => $user2->email,
    ]);
    Http::fake([
        'https://worker.test/v1/internal/revocations' => Http::response(['error' => 'down'], 503),
    ]);

    expect(app(ScimProvisioningService::class)->deprovision($team, 'ext-user-2'))->toBeFalse();
    expect($user2->fresh()->deactivated_at)->not->toBeNull();

    // The directory sends the event again once the engine is back.
    Http::swap(new Factory);
    Http::fake(['https://worker.test/v1/internal/revocations' => Http::response(['revoked' => true])]);
    expect(app(ScimProvisioningService::class)->deprovision($team, 'ext-user-2'))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request['jti'] === "user:{$user2->id}");
});

test('org credentials say when they were issued, which is what outlives a removal', function () {
    configureSigning(testSigningKey());
    $this->freezeSecond();
    $team = Team::factory()->create();
    $user = User::factory()->create();
    $jwt = OrgJwtService::default();

    foreach ([
        $jwt->mint($team, $user, TeamRole::Member),
        $jwt->mintFor($team->slug, (string) $user->id, TeamRole::Member),
    ] as $minted) {
        $claims = json_decode(base64_decode(strtr(explode('.', $minted['token'])[1], '-_', '+/')), true);

        expect($claims['issued_at'])->toBe(now()->timestamp);
    }
});

test('an agent that reads an artifact as text is audited in regulated mode', function (bool $regulated) {
    config([
        'artfct.self_hosted' => true,
        'artfct.regulated_mode' => $regulated,
        'indexing.enabled' => true,
        'services.worker.base_url' => 'https://worker.test',
    ]);
    $team = Team::factory()->create(['slug' => 'read-audit']);
    $token = remoteMcpToken($team);
    ArtifactIndexEntry::factory()->create([
        'team_id' => $team->id,
        'artifact_id' => 'abc123def4567',
        'extracted_text' => 'Patient intake plan.',
        'version' => 1,
    ]);
    Http::fakeSequence('worker.test/v1/artifacts/*')
        ->push(['error' => ['code' => 'artifact_not_found']], 404)
        ->push(['id' => 'abc123def4567', 'version' => 1, 'provenance' => ['agent' => 'claude']]);
    $read = fn () => $this->withToken($token)->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'read_artifact', 'arguments' => ['id' => 'abc123def4567']],
    ])->assertOk();
    $views = fn () => AuditEvent::query()->where('event_type', AuditEventType::ArtifactViewed)->get();

    $read()->assertJsonPath('result.isError', true);
    expect($views())->toHaveCount(0);

    $read()->assertJsonPath('result.structuredContent.content.text', 'Patient intake plan.');
    expect($views())->toHaveCount($regulated ? 1 : 0);

    if ($regulated) {
        $view = $views()->sole();
        expect($view->target)->toBe('artifact:abc123def4567')
            ->and($view->team_id)->toBe($team->id)
            ->and($view->actor)->toBe((string) $team->members()->first()->id)
            ->and($view->ip)->toBe('127.0.0.1');
    }
})->with(['regulated' => true, 'not regulated' => false]);

test('an agent source read names the agent address to the engine only when self-hosted', function (bool $selfHosted) {
    config(['artfct.self_hosted' => $selfHosted, 'services.worker.base_url' => 'https://worker.test']);
    $team = Team::factory()->create(['slug' => 'read-forward']);
    Http::fake(['worker.test/*' => Http::response(['content' => 'x', 'version' => 1])]);

    $this->withToken(remoteMcpToken($team))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'read_artifact', 'arguments' => ['id' => 'abc123def4567', 'format' => 'source']],
    ])->assertOk()->assertJsonPath('result.isError', false);

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/source')
        && $request->header('X-Forwarded-For') === ($selfHosted ? ['127.0.0.1'] : []));
})->with(['self-hosted' => true, 'hosted' => false]);

test('settings pushed in regulated mode carry the stored public sharing value', function () {
    config([
        'artfct.regulated_mode' => true,
        'services.worker.base_url' => 'https://worker.test',
        'services.worker.limits_write_secret' => 'secret',
    ]);
    $allowed = Team::factory()->create(['slug' => 'push-allowed', 'public_sharing_allowed' => true]);
    $refused = Team::factory()->create(['slug' => 'push-refused', 'public_sharing_allowed' => false]);
    Http::fake(['worker.test/*' => Http::response(['org' => 'x'])]);

    foreach ([$allowed, $refused] as $team) {
        OrgSettingsWriter::default()->pushArtifactDb($team, true);
        OrgSettingsWriter::default()->pushExternalOrigins($team, false);
    }

    expect(Http::recorded()->map(fn (array $pair): array => [$pair[0]['org'], $pair[0]['public_sharing_allowed']])->all())->toBe([
        ['push-allowed', true],
        ['push-allowed', true],
        ['push-refused', false],
        ['push-refused', false],
    ]);
});
