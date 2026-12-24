<?php

use App\Actions\Teams\CreateTeam;
use App\Enums\AuditEventType;
use App\Enums\AuthMode;
use App\Enums\Plan;
use App\Enums\TeamRole;
use App\Models\AuditEvent;
use App\Models\Team;
use App\Models\TeamInvitation;
use App\Models\User;
use App\Services\Auth\OrgTokenRevoker;
use App\Services\AuthKit\AuthKitProfile;
use App\Services\AuthKit\FakeAuthKitClient;
use App\Services\Billing\PlanGate;
use App\Services\Billing\TeamTrialService;
use App\Services\Polis\FakePolisClient;
use App\Services\Readiness\IntegrationReadiness;
use App\Services\SelfHosted\FirstRunSetup;
use App\Support\TeamSignIn;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;

const LOCAL_SETUP_TOKEN = 'readable-setup-token';
const LOCAL_PASSWORD = 'correct horse battery';

beforeEach(function () {
    config([
        'artfct.self_hosted' => true,
        'artfct.setup_token' => LOCAL_SETUP_TOKEN,
        'services.workos' => ['client_id' => null, 'secret' => null, 'redirect_url' => null, 'staff_organization_id' => null],
    ]);
});

/** @param  array<string, string>  $overrides */
function setupForm(array $overrides = []): array
{
    return [
        'setup_token' => LOCAL_SETUP_TOKEN,
        'organization' => 'Acme Health',
        'name' => 'Ada Admin',
        'email' => 'Ada@Acme.test',
        'password' => LOCAL_PASSWORD,
        'password_confirmation' => LOCAL_PASSWORD,
        ...$overrides,
    ];
}

function finishSetup(): void
{
    DB::table('self_hosted_setups')->insert(['id' => 1, 'completed_at' => now()]);
}

function localAdmin(string $email = 'ada@acme.test'): User
{
    $user = User::factory()->create(['email' => $email, 'password' => LOCAL_PASSWORD]);
    app(CreateTeam::class)->handle($user, 'Acme Health');

    return $user->fresh();
}

test('a fresh deployment is set up once and signs the first admin in', function () {
    test()->get(route('login'))->assertRedirect(route('setup.show'));
    test()->get(route('setup.show'))->assertInertia(fn (Assert $page) => $page->component('auth/setup')->where('tokenConfigured', true));

    test()->post(route('setup.store'), setupForm())->assertRedirect(route('dashboard', ['current_team' => 'acme-health']));

    $admin = User::query()->sole();
    test()->assertAuthenticatedAs($admin);
    expect($admin->email)->toBe('ada@acme.test')
        ->and(Hash::check(LOCAL_PASSWORD, $admin->password))->toBeTrue()
        ->and($admin->teamRole(Team::query()->sole()))->toBe(TeamRole::Admin)
        ->and($admin->currentTeam->slug)->toBe('acme-health');

    auth()->logout();
    test()->get(route('setup.show'))->assertRedirect(route('login'));
    test()->post(route('setup.store'), setupForm(['email' => 'second@acme.test']))->assertRedirect(route('login'));
    expect(User::query()->count())->toBe(1);
    test()->get(route('login'))->assertInertia(fn (Assert $page) => $page->component('auth/password-login')->where('ssoTeams', []));
});

test('setup needs the operator token', function (string $configured, string $given) {
    config(['artfct.setup_token' => $configured]);

    test()->post(route('setup.store'), setupForm(['setup_token' => $given]))->assertSessionHasErrors('setup_token');

    test()->assertGuest();
    expect(User::query()->count())->toBe(0)->and(DB::table('self_hosted_setups')->count())->toBe(0);
})->with([
    'wrong' => [LOCAL_SETUP_TOKEN, 'another-setup-token'],
    'not configured' => ['', 'anything'],
    'too short to be safe' => ['short', 'short'],
]);

test('setup refuses a weak or mistyped password', function (array $overrides) {
    test()->post(route('setup.store'), setupForm($overrides))->assertSessionHasErrors('password');
    expect(User::query()->count())->toBe(0);
})->with([
    'too short' => [['password' => 'short', 'password_confirmation' => 'short']],
    'longer than bcrypt reads' => [['password' => str_repeat('a', 73), 'password_confirmation' => str_repeat('a', 73)]],
    'not repeated' => [['password_confirmation' => 'something else entirely']],
]);

test('a second setup that arrives at the same moment creates nothing', function () {
    finishSetup();

    expect(app(FirstRunSetup::class)->complete('Eve', 'eve@evil.test', LOCAL_PASSWORD, 'Evil'))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and(Team::query()->count())->toBe(0);
});

test('setup stays closed after every account is gone', function () {
    finishSetup();

    test()->post(route('setup.store'), setupForm())->assertRedirect(route('login'));
    expect(User::query()->count())->toBe(0);
});

test('an email that is already taken leaves setup open and creates nothing', function () {
    User::factory()->create(['email' => 'ada@acme.test']);

    expect(fn () => app(FirstRunSetup::class)->complete('Ada', 'ada@acme.test', LOCAL_PASSWORD, 'Acme'))->toThrow(Exception::class)
        ->and(DB::table('self_hosted_setups')->count())->toBe(0);
});

test('the right password signs in, in a new session, and returns to the page asked for', function () {
    finishSetup();
    $admin = localAdmin();
    test()->get(route('account.show'))->assertRedirect(route('login'));
    $before = session()->getId();

    test()->withSession(['staff_session' => ['user_id' => $admin->id, 'at' => now()->timestamp], TeamSignIn::SESSION_KEY => [$admin->current_team_id => $admin->id]])
        ->post(route('login.password'), ['email' => ' ADA@acme.test ', 'password' => LOCAL_PASSWORD])
        ->assertRedirect(route('account.show'))
        ->assertSessionMissing('staff_session')
        ->assertSessionMissing(TeamSignIn::SESSION_KEY);

    test()->assertAuthenticatedAs($admin);
    expect(session()->getId())->not->toBe($before);
});

test('the browser loads the next page in full, so a page that is not Inertia opens', function () {
    finishSetup();
    localAdmin();

    test()->withSession(['url.intended' => 'https://ai-tool.test/callback'])
        ->post(route('login.password'), ['email' => 'ada@acme.test', 'password' => LOCAL_PASSWORD], ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', 'https://ai-tool.test/callback');
});

test('every refused sign-in reads the same', function (Closure $account, string $password) {
    finishSetup();
    $account();

    test()->post(route('login.password'), ['email' => 'ada@acme.test', 'password' => $password])
        ->assertSessionHasErrors(['email' => 'That email and password do not match an account.']);
    test()->assertGuest();
})->with([
    'wrong password' => [fn () => localAdmin(), 'not the password'],
    'no such account' => [fn () => null, LOCAL_PASSWORD],
    'deactivated' => [fn () => localAdmin()->forceFill(['deactivated_at' => now()])->save(), LOCAL_PASSWORD],
    'a bot' => [fn () => localAdmin()->forceFill(['is_bot' => true])->save(), LOCAL_PASSWORD],
    'signs in only through SSO' => [fn () => localAdmin()->forceFill(['password' => null])->save(), LOCAL_PASSWORD],
]);

test('guesses against one account are limited', function () {
    finishSetup();
    localAdmin();
    $attempt = fn (string $email, string $password = 'not the password') => test()->post(route('login.password'), ['email' => $email, 'password' => $password]);

    foreach (range(1, 5) as $_) {
        $attempt('ada@acme.test')->assertSessionHasErrors('email');
    }

    $attempt(' ADA@acme.test', LOCAL_PASSWORD)->assertTooManyRequests();
    test()->assertGuest();
    $attempt('someone-else@acme.test')->assertSessionHasErrors('email');
});

test('a password does not open a team that requires SSO', function () {
    finishSetup();
    $admin = localAdmin();
    $team = $admin->currentTeam;
    $open = fn () => test()->actingAs($admin)->get(route('dashboard', ['current_team' => $team->slug]));

    $open()->assertOk();
    $team->forceFill(['auth_mode' => AuthMode::Polis])->save();
    expect($open()->status())->not->toBe(200);
});

test('the WorkOS paths and its stand-in are closed', function () {
    finishSetup();
    config(['services.authkit.dev_login_enabled' => true]);
    $code = FakeAuthKitClient::codeFor(new AuthKitProfile(externalId: 'x', provider: 'GoogleOAuth', email: 'eve@evil.test', emailVerified: true, firstName: 'Eve', lastName: null, avatar: null));

    test()->get(route('authenticate', ['code' => $code]))->assertNotFound();
    test()->post(route('authkit.dev-login'), ['email' => 'eve@evil.test', 'provider' => 'GoogleOAuth'])->assertNotFound();
    test()->assertGuest();
    expect(User::query()->count())->toBe(0);
});

test('local sign-in does not exist on hosted Artfct or next to WorkOS', function (array $config) {
    config($config);
    localAdmin();

    test()->get(route('setup.show'))->assertNotFound();
    test()->post(route('setup.store'), setupForm())->assertNotFound();
    test()->post(route('setup.store'), [])->assertNotFound();
    test()->post(route('login.password'), ['email' => 'ada@acme.test', 'password' => LOCAL_PASSWORD])->assertNotFound();
    test()->artisan('self-hosted:recover-admin', ['email' => 'ada@acme.test', '--generate' => true])->assertFailed();
    test()->assertGuest();
})->with([
    'hosted' => [['artfct.self_hosted' => false]],
    'WorkOS configured' => [['services.workos.client_id' => 'client_1', 'services.workos.secret' => 'sk', 'services.workos.redirect_url' => 'https://x.test']],
    'only a WorkOS client id' => [['services.workos.client_id' => 'client_1']],
    'only a WorkOS secret' => [['services.workos.secret' => 'sk']],
]);

test('the return address that .env.example fills in does not turn local sign-in off', function () {
    config(['services.workos.redirect_url' => 'https://artfct.corp/authenticate']);

    test()->get(route('setup.show'))->assertOk();
});

test('sign-in offers SSO for the organizations that turned it on', function () {
    finishSetup();
    Team::factory()->create(['name' => 'Password Only', 'auth_mode' => AuthMode::AuthKit]);
    Team::factory()->create(['name' => 'Beta', 'slug' => 'beta', 'auth_mode' => AuthMode::Dual]);
    Team::factory()->create(['name' => 'Alpha', 'slug' => 'alpha', 'auth_mode' => AuthMode::Polis]);

    test()->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('ssoTeams', [['name' => 'Alpha', 'slug' => 'alpha'], ['name' => 'Beta', 'slug' => 'beta']]));
});

test('someone the directory has not added gets an answer they can act on', function () {
    finishSetup();
    Team::factory()->create(['name' => 'Acme Health', 'slug' => 'acme']);
    $code = FakePolisClient::codeFor(new AuthKitProfile(externalId: 'p-9', provider: 'polis', email: 'new@acme.test', emailVerified: true, firstName: 'New', lastName: null, avatar: null), 'acme', 'artfct');

    test()->withSession(['polis_state' => 'good'])
        ->get(route('sso.authenticate', ['team' => 'acme', 'code' => $code, 'state' => 'good']))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['sso' => 'Your organization has not added you to Artfct yet. Ask an admin of Acme Health to invite you, then try again.']);
    test()->assertGuest();
});

function ssoSignIn(string $email, bool $verified = true, ?string $externalId = null): TestResponse
{
    $code = FakePolisClient::codeFor(new AuthKitProfile(externalId: $externalId ?? 'idp-'.$email, provider: 'polis', email: $email, emailVerified: $verified, firstName: 'Nina', lastName: 'Nurse', avatar: null), 'acme', 'artfct');

    return test()->withSession(['polis_state' => 'good'])->get(route('sso.authenticate', ['team' => 'acme', 'code' => $code, 'state' => 'good']));
}

function inviteToAcme(array $invitation = []): TeamInvitation
{
    finishSetup();
    $team = Team::factory()->create(['name' => 'Acme Health', 'slug' => 'acme', 'plan' => Plan::Enterprise]);

    return TeamInvitation::factory()->for($team)->create(['email' => 'Nina@acme.test', 'role' => TeamRole::Member, 'expires_at' => now()->addDay(), ...$invitation]);
}

test('an invited person joins through the identity provider without a directory', function () {
    $invitation = inviteToAcme();
    test()->post(route('invitations.join', $invitation))->assertRedirect();

    ssoSignIn('nina@acme.test')->assertRedirect(route('dashboard', ['current_team' => 'acme']));

    $user = User::query()->where('email', 'nina@acme.test')->sole();
    test()->assertAuthenticatedAs($user);
    expect($user->name)->toBe('Nina Nurse')
        ->and($user->teamRole($invitation->team))->toBe(TeamRole::Member)
        ->and($invitation->fresh()->isAccepted())->toBeTrue()
        ->and($user->externalIdentities()->count())->toBe(1);

    Auth::logout();
    ssoSignIn('nina@acme.test')->assertRedirect(route('dashboard', ['current_team' => 'acme']));
    expect(User::query()->where('email', 'nina@acme.test')->count())->toBe(1);
});

test('an account that belongs to no organization can be invited back', function () {
    $invitation = inviteToAcme();
    $user = User::factory()->create(['email' => 'nina@acme.test']);

    ssoSignIn('nina@acme.test')->assertRedirect(route('dashboard', ['current_team' => 'acme']));
    expect($user->fresh()->teamRole($invitation->team))->toBe(TeamRole::Member);
});

test('single sign-on opens no account without a usable invitation', function (Closure $arrange, bool $verified = true) {
    $arrange();
    $users = User::query()->count();

    ssoSignIn('nina@acme.test', $verified)->assertRedirect(route('login'))->assertSessionHasErrors('sso');

    test()->assertGuest();
    expect(User::query()->count())->toBe($users)
        ->and(Team::query()->where('slug', 'acme')->sole()->memberships()->count())->toBe(0);
})->with([
    'expired' => [fn () => inviteToAcme(['expires_at' => now()->subMinute()])],
    'already used' => [fn () => inviteToAcme(['accepted_at' => now()])],
    'for someone else' => [fn () => inviteToAcme(['email' => 'other@acme.test'])],
    'for another organization' => [fn () => inviteToAcme(['team_id' => Team::factory()->create()->id])],
    'an unverified email' => [fn () => inviteToAcme(), false],
    'an account in another organization' => [function () {
        inviteToAcme();
        memberOfTeam(Team::factory()->create(), TeamRole::Admin)->forceFill(['email' => 'nina@acme.test'])->save();
    }],
    'a deactivated account' => [function () {
        inviteToAcme();
        User::factory()->create(['email' => 'nina@acme.test', 'deactivated_at' => now()]);
    }],
]);

test('a removed person can be invited back after their email address changed', function () {
    $team = inviteToAcme()->team;
    ssoSignIn('nina@acme.test', externalId: 'idp-7');
    $user = User::query()->where('email', 'nina@acme.test')->sole();
    $team->memberships()->where('user_id', $user->id)->delete();
    Auth::logout();
    TeamInvitation::factory()->for($team)->create(['email' => 'nina.new@acme.test', 'role' => TeamRole::Viewer, 'expires_at' => now()->addDay()]);
    $users = User::query()->count();

    ssoSignIn('nina.new@acme.test', externalId: 'idp-7')->assertRedirect(route('dashboard', ['current_team' => 'acme']));

    test()->assertAuthenticatedAs($user);
    expect($user->fresh()->teamRole($team))->toBe(TeamRole::Viewer)
        ->and(User::query()->count())->toBe($users);
});

test('a changed email address does not get a deactivated person back in', function () {
    $team = inviteToAcme()->team;
    ssoSignIn('nina@acme.test', externalId: 'idp-7');
    $user = User::query()->where('email', 'nina@acme.test')->sole();
    $team->memberships()->where('user_id', $user->id)->delete();
    $user->forceFill(['deactivated_at' => now()])->save();
    Auth::logout();
    TeamInvitation::factory()->for($team)->create(['email' => 'nina.new@acme.test', 'expires_at' => now()->addDay()]);

    ssoSignIn('nina.new@acme.test', externalId: 'idp-7')->assertRedirect(route('login'))->assertSessionHasErrors('sso');
    test()->assertGuest();
});

test('someone an admin removed cannot come back with an unused invitation', function () {
    $invitation = inviteToAcme();
    $team = $invitation->team;
    $admin = memberOfTeam($team, TeamRole::Admin);
    $member = memberOfTeam($team, TeamRole::Member);
    $member->forceFill(['email' => 'nina@acme.test', 'current_team_id' => $team->id])->save();
    $this->mock(OrgTokenRevoker::class)->shouldReceive('revokeForMember')->andReturnTrue();

    $this->actingAs($admin)->delete(route('teams.members.destroy', [$team, $member]))->assertRedirect();
    Auth::logout();

    ssoSignIn('nina@acme.test')->assertRedirect(route('login'))->assertSessionHasErrors('sso');
    expect($member->fresh()->teamRole($team))->toBeNull();
});

test('a team can be deleted when a member has no personal team', function () {
    $team = Team::factory()->create();
    $admin = memberOfTeam($team, TeamRole::Admin);
    $member = memberOfTeam($team, TeamRole::Member);
    $member->forceFill(['current_team_id' => $team->id])->save();

    $this->actingAs($admin)->delete(route('teams.destroy', $team), ['name' => $team->name])->assertRedirect(route('teams.index'));

    expect($team->fresh()->trashed())->toBeTrue()
        ->and($member->fresh()->current_team_id)->toBeNull();
});

test('hosted Artfct still creates no account from single sign-on', function () {
    inviteToAcme();
    config(['artfct.self_hosted' => false]);

    ssoSignIn('nina@acme.test')->assertRedirect(route('teams.edit', ['team' => 'acme']));
    expect(User::query()->where('email', 'nina@acme.test')->exists())->toBeFalse();
});

test('a self-hosted team never starts a trial, so search keeps working after 90 days', function () {
    $team = localAdmin()->currentTeam;

    expect($team->plan)->toBe(Plan::Enterprise)->and($team->trial_ends_at)->toBeNull();
    test()->travel(120)->days();
    app(TeamTrialService::class)->expireIfDue($team);
    expect(PlanGate::hasTeamFeatures($team->fresh()))->toBeTrue();

    config(['artfct.self_hosted' => false]);
    $hosted = app(CreateTeam::class)->handle(User::factory()->create(), 'Hosted');
    expect($hosted->plan)->toBe(Plan::Team)->and($hosted->trial_ends_at)->not->toBeNull();
});

test('the recovery command lets an admin back into a team that requires SSO', function () {
    finishSetup();
    $admin = localAdmin();
    $team = $admin->currentTeam;
    $team->forceFill(['auth_mode' => AuthMode::Polis])->save();
    DB::table('sessions')->insert(['id' => 'old', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => now()->timestamp]);

    test()->artisan('self-hosted:recover-admin', ['email' => 'Ada@acme.test'])
        ->expectsQuestion('New password', 'a different long password')
        ->assertSuccessful();

    expect($team->fresh()->auth_mode)->toBe(AuthMode::Dual)
        ->and(DB::table('sessions')->where('user_id', $admin->id)->count())->toBe(0)
        ->and(AuditEvent::query()->where('event_type', AuditEventType::AuthModeChanged)->where('team_id', $team->id)->exists())->toBeTrue();

    test()->post(route('login.password'), ['email' => 'ada@acme.test', 'password' => LOCAL_PASSWORD])->assertSessionHasErrors('email');
    test()->post(route('login.password'), ['email' => 'ada@acme.test', 'password' => 'a different long password'])->assertRedirect();
    test()->get(route('dashboard', ['current_team' => $team->slug]))->assertOk();
});

test('the recovery command refuses anyone who is not an active admin', function (Closure $account) {
    $account();

    test()->artisan('self-hosted:recover-admin', ['email' => 'ada@acme.test', '--generate' => true])->assertFailed();
})->with([
    'nobody' => [fn () => null],
    'a member' => [fn () => User::factory()->create(['email' => 'ada@acme.test'])],
    'deactivated' => [fn () => localAdmin()->forceFill(['deactivated_at' => now()])->save()],
]);

test('readiness asks for Polis and not for WorkOS or Stripe', function () {
    expect(array_column(app(IntegrationReadiness::class)->check(), 'name'))->toBe(['Single sign-on (Polis)', 'Invitation email', 'Worker and org-token keys']);

    config(['artfct.self_hosted' => false]);
    expect(array_column(app(IntegrationReadiness::class)->check(), 'name'))->toBe(['WorkOS sign-in', 'Stripe payments', 'Invitation email', 'Worker and org-token keys']);
});

test('one company behind one proxy is not held to the hosted limits', function () {
    $mcpKeys = fn (): array => array_column((RateLimiter::limiter('mcp'))(Request::create('/mcp', 'POST')), 'key');
    $signInLimit = fn (string $selfHosted): int => (function () use ($selfHosted): int {
        $before = $_SERVER['ARTFCT_SELF_HOSTED'] ?? null;
        $_SERVER['ARTFCT_SELF_HOSTED'] = $selfHosted;

        try {
            return (int) (require config_path('auth.php'))['throttle_per_minute'];
        } finally {
            if ($before === null) {
                unset($_SERVER['ARTFCT_SELF_HOSTED']);
            } else {
                $_SERVER['ARTFCT_SELF_HOSTED'] = $before;
            }
        }
    })();

    expect($mcpKeys())->toBe(['mcp:127.0.0.1'])
        ->and($signInLimit('true'))->toBe(600)
        ->and($signInLimit('false'))->toBe(20);

    config(['artfct.self_hosted' => false]);
    expect($mcpKeys())->toBe(['mcp-org:127.0.0.1', 'mcp:127.0.0.1']);
});
