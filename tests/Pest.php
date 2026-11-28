<?php

use App\Enums\TeamRole;
use App\Models\ExternalIdentity;
use App\Models\OAuthClient;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use App\Services\Templates\TemplateCatalog;
use App\Services\WorkerEvents\WorkerEventSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Browser');

// CI runs the whole browser suite in parallel on a small runner, where pages
// can hydrate slower than the plugin's 5s default. Only failing assertions wait longer.
pest()->browser()->timeout(15_000);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Creates a user with the given role on the given team. Shared across
 * Identity/Teams/Console feature tests (specs 06-08).
 */
function memberOfTeam(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->memberships()->create(['user_id' => $user->id, 'role' => $role]);

    return $user;
}

/**
 * POSTs a Slack slash-command payload to the Slack route, signed the way
 * Slack signs it (spec 15). Sets the signing secret in config unless told
 * not to, so callers can exercise the unset-secret path.
 *
 * @param  array<string, string>  $payload
 * @param  array<string, string|null>  $headerOverrides  A null value drops that header.
 */
function postSlackCommand(array $payload, ?int $timestamp = null, string $signingSecret = 'slack-test-secret', array $headerOverrides = [], bool $configureSecret = true): TestResponse
{
    if ($configureSecret) {
        config(['services.slack.signing_secret' => 'slack-test-secret']);
    }

    $body = json_encode($payload);
    $timestamp ??= now()->timestamp;
    $headers = array_merge([
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", $signingSecret),
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $headerOverrides);

    return test()->call('POST', '/api/slack/commands', [], [], [], array_filter($headers, fn ($value) => $value !== null), $body);
}

/**
 * POSTs a correctly signed Worker event to `/internal/worker-events`.
 *
 * @param  array<string, mixed>  $overrides
 */
function postWorkerEvent(array $overrides = [], ?int $timestamp = null, ?string $secret = 'test-secret'): TestResponse
{
    $body = json_encode(array_merge([
        'id' => (string) Str::uuid(),
        'type' => 'artifact.created',
        'org_id' => 'acme',
        'occurred_at' => now()->toRfc3339String(),
        'data' => [],
    ], $overrides));
    $timestamp ??= time();

    return test()->call('POST', '/internal/worker-events', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_ARTFCT_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_ARTFCT_SIGNATURE' => WorkerEventSignature::sign($secret ?? '', $timestamp, $body),
    ], $body);
}

/**
 * Shared helpers for tests that need the org-token signing key.
 */
function testSigningKey(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);

    return $pem;
}

function configureSigning(string $pem, string $kid = 'staging-2026-09'): void
{
    config([
        'services.org_jwt.private_key' => $pem,
        'services.org_jwt.kid' => $kid,
        'services.org_jwt.issuer' => 'https://artfct.dev',
        'services.org_jwt.audience' => 'artfct-engine',
        'services.org_jwt.worker_base_url' => 'https://worker.test',
        'services.org_jwt.jwks_write_secret' => 'jwks-secret',
    ]);
}

/**
 * The registered public client the OAuth tests act as: a native app that
 * redirects to a loopback address, the shape dynamic registration produces.
 *
 * @param  list<string>  $redirectUris
 */
function oauthTestClient(array $redirectUris = ['http://127.0.0.1:43123/callback', 'http://127.0.0.1:43123/oauth/callback']): OAuthClient
{
    return OAuthClient::query()->firstOrCreate(
        ['client_id' => 'test-native-client'],
        [
            'client_name' => 'Test native client',
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'client_id_issued_at' => now()->timestamp,
        ],
    );
}

function oauthParameters(string $challenge, array $overrides = []): array
{
    oauthTestClient();

    $parameters = array_merge([
        'response_type' => 'code',
        'client_id' => 'test-native-client',
        'redirect_uri' => 'http://127.0.0.1:43123/callback',
        'scope' => 'artifacts:read artifacts:deploy',
        'state' => 'state-123',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ], $overrides);

    $parameters['consent_token'] = oauthConsentToken($parameters);

    return $parameters;
}

function oauthConsentToken(array $parameters): string
{
    $payload = json_encode([
        'client_id' => $parameters['client_id'],
        'redirect_uri' => $parameters['redirect_uri'],
        'scope' => $parameters['scope'],
        'state' => $parameters['state'] ?? null,
        'code_challenge' => $parameters['code_challenge'],
        'code_challenge_method' => $parameters['code_challenge_method'],
        ...isset($parameters['resource']) ? ['resource' => $parameters['resource']] : [],
    ], JSON_THROW_ON_ERROR);

    return hash_hmac('sha256', $payload, (string) config('app.key'));
}

function oauthChallenge(string $verifier): string
{
    return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
}

/*
 * The template fixture catalog lives here rather than in one of the
 * `tests/Feature/Templates/*` files: both the catalog tests and the pull
 * tests copy `tests/Fixtures/templates` into a temp dir, and two file-local
 * helpers with the same name fatal when the suite loads both files.
 */

/**
 * Copy the template fixtures to a temp dir, bind it as the catalog, and
 * return it. Pass an explicit dir when the test mutates the copy in place.
 */
function fixtureCatalog(?string $copyTo = null): TemplateCatalog
{
    $dir = $copyTo ?? sys_get_temp_dir().'/templates-'.uniqid();
    File::copyDirectory(base_path('tests/Fixtures/templates'), $dir);
    app()->bind(TemplateCatalog::class, fn () => new TemplateCatalog($dir));

    return new TemplateCatalog($dir);
}

function remoteMcpToken(Team $team, TeamRole $role = TeamRole::Admin): string
{
    configureSigning(testSigningKey());

    $user = memberOfTeam($team, $role);

    return OrgJwtService::default()->mint($team, $user, $role)['token'];
}

/*
 * The isolated-origin link fixtures live here rather than in `ConsoleTest.php`
 * for the same reason `configureOrgJwt()` does: the MCP tool tests mint through
 * the same `ArtifactAccessLink` the console does, so a verifier defined in one
 * of those files would leave it unrunnable on its own and could quietly become
 * two verifiers that disagree.
 */

/** Shared signing secret for the isolated-origin link tests. */
const ARTIFACT_LINK_SECRET = 'artifact-link-test-secret';

/** A 32-character lowercase hex public artifact id, the only shape the isolated hostname accepts. */
const ARTIFACT_LINK_ID = '0123456789abcdef0123456789abcdef';

function configureArtifactLinks(string $secret = ARTIFACT_LINK_SECRET, string $suffix = '.artfct.dev'): void
{
    config([
        'services.artifact_access.token_secret' => $secret,
        'services.artifact_access.origin_suffix' => $suffix,
        'services.artifact_access.token_ttl_minutes' => 60,
    ]);
}

/**
 * Stands in for the Worker's `verify_access_token` (`backend/src/lib.rs`),
 * re-deriving the HMAC from the documented wire form instead of trusting the
 * minter — a disagreement about the token has to fail here, not pass because
 * one side asserted its own output. Both the legacy
 * `<artifact_id>.<expires_at_unix>.<hmac_hex>` and the viewer-bound
 * `<artifact_id>.<expires_at_unix>.<viewer>.<scope>.<hmac_hex>` are accepted,
 * exactly as the Worker accepts them.
 */
function artifactTokenVerifies(string $token, string $artifactId, string $secret, int $now): bool
{
    $parts = explode('.', $token);

    if (count($parts) === 3) {
        [$id, $expiresAt, $mac] = $parts;
        $message = "{$id}.{$expiresAt}";
    } elseif (count($parts) === 5) {
        [$id, $expiresAt, $viewer, $scope, $mac] = $parts;
        $message = "{$id}.{$expiresAt}.{$viewer}.{$scope}";
    } else {
        return false;
    }

    if (! hash_equals($id, $artifactId) || ! ctype_digit($expiresAt) || $now >= (int) $expiresAt) {
        return false;
    }

    return hash_equals($mac, hash_hmac('sha256', $message, $secret));
}

/*
 * The RSA-2048 fixture keypair and `configureOrgJwt()` live here rather than in
 * one test file: `configureOrgJwt()` is used by both `Teams/OrgTokenTest.php`
 * and `ConsoleTest.php`, so a file-scoped definition made `ConsoleTest.php`
 * unrunnable on its own (the function only existed when the whole suite was
 * loaded).
 */

/**
 * Test-only RSA-2048 keypair, same one used by the backend's Rust test
 * fixtures (`backend/src/lib.rs`'s `TEST_KEY_A_DER_B64`, PEM form here).
 * Generated with `openssl genrsa 2048`; used only to sign fixture JWTs.
 */
const ORG_JWT_TEST_PRIVATE_KEY = <<<'PEM'
-----BEGIN RSA PRIVATE KEY-----
MIIEowIBAAKCAQEAuJKelmXQyzS9BeaUdOIEfv1TSowF0uWjK9tw05G5/9eFWx/s
b4RNFKXk4ERWK91DStR1UKy1VeYiyd/w/Bj/bNylKQL0sox4iZpQH8ZN6oBK0qPO
Np5WSJvAIW5VEdQCDh/nDV1rV2Zg6E0W1gXoOaRgT0Dqu+Qd0vURFNqWBmK9gWN7
BkgU963RvMYHao5apdWn1mcWP3+E6eXaoXmp0V7MpRLTphJz8mlsyr6U/NdPjVgw
Zg5jzttouNJtcFLlvwNaBXuMNlivBnjsbBp5nkmOSzeT9a7m3OvKbinWO+ffL3xW
LWQmHGPOyBnfk2o3tx9n6GMch0KrAg5S7luEKwIDAQABAoIBADCqeCYvsl3iCfUE
VyB6d7UEFnIReXeiFOP7eERQqDpNGVxtjmnY+Hn5Q9/eJNpr/NI+MrCS2T1M8N9J
rMDL1o1doC6wGNT7NM0TYwz9vI2YRiJEDptYJGgAqSgnb0bEH8aZotJjT2o8FFEs
AllsNU79iGddNodUHokBFP/qoqQL8iW4pEmvjDRWvZhLJ+9/yj8cgMMwEwCmmjgM
w5T+Ag2+A0LN5JKYrs/Lk5sk1P0Bj008NxzN5DOmDHli4DBbSgBS08UQz/vzFKSd
BXfrvAv3n33JCJt+r3OW1WI13kajtWocErAjmxbwxMn85+/A3eqN6sjpCSrLvqDg
b4mCcAECgYEA5IWGFOsNypnTUlqM9uUCT2uIo0av6VocHW+SXe8Z/EiOs12jFJSB
NPU+jY4QYkn5DNKUhqn0Gdj/xJjTNrQZAL2SkIWdOnc3u3rbwrLg6JVUzmoVyInb
so/EnDM4u2t3BHgxN6cwLFNhf104KBxrty+2XO3r5mHSCtdLwi+3SFECgYEAzsQ9
A3bnejDF2MLN65+BtPZohBeGfbcGFm5e7fl2F42Nefph45Co7cvyaCUWursRR0BI
VuAO5W8Rrwl88EmRNTBrv6n+Ppg1kJZBhG99EDWzobISh4+/IYqwh3WPcDME0u0U
LJDGxbfERRDIUz9lpc/EsnZhIuO1Og3a+V4jYbsCgYB/WVGxUpRq9XJokIHCDTlO
XRTWOMxLdKX6WXTt2BNZHm430tTQ4Tln88uaQzMqMyMRXEDdEtUvmlhejPQXpiHQ
4dRNqchHDq0GU58oT1s7Ag0ywrfE+95tEeV1Tq4s8+RtnzV+WDNmYEkTGzXyVHRK
r9Im04gE6TqORBC59LFlIQKBgHdUfB4GvpsfkN+DthI5UUNePn2VkjH1sha6BiFz
qnr3X+I45cvPDh+HZ9RBK3gDRHqJl/ZDg3VYf600XZ3T53D6DAVml2wKrkdO4GsN
aPE0/QHh4p3IETfLcgwLhgfr+em9l7oMqBst7qEpiWO6H/DtEwkoVvFq14m0u17V
vLfHAoGBAMj9sq9lMfFzTk+kthAickPoej53srNcHbg/byzejo94ZltdqhU9FbKS
Dorfdqh91T//TrDCCfClLk/AnptCzE0NlevQOwLsJwvBuaTIGZ3rlxa9NFgPLtU+
e/YuZBI1/353WWyP8mQ5W+vevP4t5RnZdnUd3+iqg/cjJrmdzm/R
-----END RSA PRIVATE KEY-----
PEM;

const ORG_JWT_TEST_PUBLIC_KEY = <<<'PEM'
-----BEGIN PUBLIC KEY-----
MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAuJKelmXQyzS9BeaUdOIE
fv1TSowF0uWjK9tw05G5/9eFWx/sb4RNFKXk4ERWK91DStR1UKy1VeYiyd/w/Bj/
bNylKQL0sox4iZpQH8ZN6oBK0qPONp5WSJvAIW5VEdQCDh/nDV1rV2Zg6E0W1gXo
OaRgT0Dqu+Qd0vURFNqWBmK9gWN7BkgU963RvMYHao5apdWn1mcWP3+E6eXaoXmp
0V7MpRLTphJz8mlsyr6U/NdPjVgwZg5jzttouNJtcFLlvwNaBXuMNlivBnjsbBp5
nkmOSzeT9a7m3OvKbinWO+ffL3xWLWQmHGPOyBnfk2o3tx9n6GMch0KrAg5S7luE
KwIDAQAB
-----END PUBLIC KEY-----
PEM;

function configureOrgJwt(): void
{
    config([
        'services.org_jwt.private_key' => ORG_JWT_TEST_PRIVATE_KEY,
        'services.org_jwt.kid' => 'test-kid',
        'services.org_jwt.worker_base_url' => 'https://worker.test',
        'services.org_jwt.revocation_write_secret' => 'test-revocation-secret',
    ]);
}

/*
 * Anything below is loaded by every test process, which is what makes it
 * usable from more than one test file. A helper or constant declared inside a
 * test file only exists when that file is loaded, so under `pest --parallel`
 * — where each worker loads just the files assigned to it — a second file
 * using it dies with "undefined function/constant". Keep cross-file helpers
 * here, not in a test file.
 */

/**
 * RUB-437: a permanent artifact is versioned under a stable id, so every
 * Laravel id check, link builder and MCP tool that names an artifact has to
 * understand the new shape (13-character lowercase base36) without losing the
 * old one (32-character lowercase hex).
 */
const STABLE_ARTIFACT_ID = 'abc123def4567';

/**
 * Creates a member of the team and links a Slack external identity to them —
 * the state every slash-command and unfurl test starts from (spec 15).
 */
function linkSlackUser(Team $team, TeamRole $role, string $slackUserId): User
{
    $user = memberOfTeam($team, $role);
    ExternalIdentity::create([
        'user_id' => $user->id,
        'provider' => 'slack',
        'external_id' => $slackUserId,
        'email' => $user->email,
        'verified_at' => now(),
    ]);

    return $user;
}

/**
 * The console URL the browser tests open to find the seeded RUB-367 artifact.
 */
function consoleUrl(Team $team): string
{
    return '/settings/teams/'.$team->slug.'/console?q=RUB367&view=list';
}

/**
 * Runs $callback with the given environment variables unset or set, in $_ENV,
 * $_SERVER and the process environment, and restores every one afterwards.
 *
 * @param  array<string, string|null>  $variables  null unsets the variable
 */
function withEnvironmentVariables(array $variables, Closure $callback): mixed
{
    $previous = [];

    foreach ($variables as $name => $value) {
        $previous[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];

        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);

            continue;
        }

        putenv("{$name}={$value}");
        $_ENV[$name] = $_SERVER[$name] = $value;
    }

    try {
        return $callback();
    } finally {
        foreach ($previous as $name => [$processValue, $envValue, $serverValue]) {
            if ($processValue === false) {
                putenv($name);
            } else {
                putenv("{$name}={$processValue}");
            }

            if ($envValue === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $envValue;
            }

            if ($serverValue === null) {
                unset($_SERVER[$name]);
            } else {
                $_SERVER[$name] = $serverValue;
            }
        }
    }
}
