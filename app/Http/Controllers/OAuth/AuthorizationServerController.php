<?php

namespace App\Http\Controllers\OAuth;

use App\Actions\OAuth\ResolveOAuthBotInstallation;
use App\Enums\AuditEventType;
use App\Enums\AuthMode;
use App\Enums\McpScope;
use App\Enums\OAuthIdentityScope;
use App\Enums\OrgTokenKind;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\McpConnection;
use App\Models\OAuthBotInstallation;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Analytics\ProductAnalytics;
use App\Services\Auth\OrgJwtService;
use App\Services\Auth\OrgTokenRevocationRetry;
use App\Services\Auth\OrgTokenRevoker;
use App\Services\Billing\PlanGate;
use App\Services\Billing\PlanGateException;
use App\Services\Governance\AuditLogger;
use App\Support\ClientIp;
use App\Support\SelfHosted;
use App\Support\TeamSignIn;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class AuthorizationServerController extends Controller
{
    private const REFRESH_GRACE_WINDOW_SECONDS = 30;

    /**
     * Keep the cached grace payload slightly longer than the authoritative
     * grace window so DB second-precision truncation and cache >= expiry
     * checks never cause a cache miss inside the 30-second window.
     */
    private const REFRESH_GRACE_CACHE_BUFFER_SECONDS = 5;

    private const UNACKNOWLEDGED_RECOVERY_WINDOW_SECONDS = 86400;

    private const MAX_UNACKNOWLEDGED_RECOVERIES = 1;

    /**
     * Exact custom-scheme redirect URI Grok Bot / Cursor MCP clients register
     * during DCR (alongside HTTPS and loopback). Rejecting it fails the whole
     * registration batch. Source: Cursor forum thread on Grok Bot redirect_uri
     * (cursor://anysphere.cursor-mcp/oauth/callback).
     */
    private const CURSOR_MCP_REDIRECT_URI = 'cursor://anysphere.cursor-mcp/oauth/callback';

    public function authorizationServerMetadata(): JsonResponse
    {
        return response()->json([
            'issuer' => $this->issuer(),
            'authorization_endpoint' => route('oauth.authorize'),
            'token_endpoint' => route('oauth.token'),
            'revocation_endpoint' => route('oauth.revoke'),
            'registration_endpoint' => route('oauth.register'),
            'userinfo_endpoint' => route('oauth.userinfo'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => OAuthIdentityScope::withMcpScopes(),
            'token_endpoint_auth_methods_supported' => ['none'],
            'client_id_metadata_document_supported' => false,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'client_name' => ['required', 'string', 'max:128'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['required', 'string', 'max:2048', 'distinct'],
            'grant_types' => ['nullable', 'array', 'min:1', 'max:2'],
            'grant_types.*' => ['string', 'in:authorization_code,refresh_token'],
            'response_types' => ['nullable', 'array', 'min:1', 'max:1'],
            'response_types.*' => ['string', 'in:code'],
            'token_endpoint_auth_method' => ['nullable', 'string', 'in:none'],
        ]);
        if ($validator->fails()) {
            return $this->registrationError('The client metadata is invalid.');
        }
        $validated = $validator->validated();

        foreach ($validated['redirect_uris'] as $redirectUri) {
            if (! $this->isAllowedRedirectUri($redirectUri)) {
                return $this->registrationError(
                    'Every redirect URI must use HTTPS or a loopback HTTP address.',
                );
            }
        }

        $redirectUris = array_values($validated['redirect_uris']);
        $grantTypes = $validated['grant_types'] ?? ['authorization_code', 'refresh_token'];
        $responseTypes = $validated['response_types'] ?? ['code'];

        // A public client has no secret, so handing back the client it already
        // registered gives the caller nothing new. Clients such as Antigravity
        // register on every launch with identical metadata; answering those from
        // the existing row keeps them from filling the table or spending the
        // creation budget below.
        $client = $this->findMatchingClient($validated['client_name'], $redirectUris, $grantTypes, $responseTypes);

        if ($client === null) {
            $limitKey = 'oauth-registration:'.ClientIp::for($request);

            if (RateLimiter::tooManyAttempts($limitKey, (int) config('auth.oauth_registration_per_hour', 60))) {
                return response()->json([
                    'error' => 'temporarily_unavailable',
                    'error_description' => 'Too many new clients were registered. Try again later.',
                ], 429)->withHeaders([
                    'Retry-After' => (string) RateLimiter::availableIn($limitKey),
                    'Cache-Control' => 'no-store',
                    'Pragma' => 'no-cache',
                ]);
            }

            RateLimiter::hit($limitKey, 3600);

            $client = OAuthClient::query()->create([
                'client_id' => 'artfct_'.Str::lower(Str::random(32)),
                'client_name' => $validated['client_name'],
                'redirect_uris' => $redirectUris,
                'grant_types' => $grantTypes,
                'response_types' => $responseTypes,
                'token_endpoint_auth_method' => 'none',
                'client_id_issued_at' => now()->timestamp,
            ]);
        }

        return response()->json([
            'client_id' => $client->client_id,
            'client_id_issued_at' => $client->client_id_issued_at,
            'client_name' => $client->client_name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => $client->response_types,
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
        ], 201);
    }

    public function protectedResourceMetadata(string $path = 'mcp'): JsonResponse
    {
        return response()->json([
            'resource' => url('/'.$path),
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => OAuthIdentityScope::withMcpScopes(),
            'bearer_methods_supported' => ['header'],
        ]);
    }

    /**
     * Return the organizations visible to the OAuth user so CLI clients can
     * offer explicit context switching without asking users to paste tokens.
     */
    public function organizations(Request $request): JsonResponse
    {
        $header = $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        try {
            $claims = OrgJwtService::default()->verify(substr($header, 7));
        } catch (\Throwable) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        $orgToken = OrgToken::query()->where('jti', $claims['jti'])->first();
        $user = User::query()->find($claims['user_id']);
        if ($orgToken?->revoked_at !== null || ! $user instanceof User) {
            return response()->json(['error' => 'invalid_token'], 401);
        }

        if ($orgToken instanceof OrgToken) {
            $orgToken->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return response()->json([
            'organizations' => $user->teams()->get(['teams.id', 'teams.name', 'teams.slug'])->map(function (Team $team) use ($user, $claims): array {
                return [
                    'name' => $team->name,
                    'slug' => $team->slug,
                    'role' => $user->teamRole($team)?->value,
                    'selected' => $team->slug === $claims['org_id'],
                ];
            })->values(),
        ])->header('Cache-Control', 'no-store');
    }

    /**
     * OIDC UserInfo for OpenAI's plugin auth contract (Spec 22 / RUB-606).
     * Requires the `openid` identity scope; `email` is included only when
     * that scope was granted. `email_verified` follows `users.email_verified_at`.
     */
    public function userinfo(Request $request): JsonResponse
    {
        $header = $request->header('Authorization', '');
        if (! str_starts_with($header, 'Bearer ')) {
            return $this->userinfoTokenError();
        }

        try {
            $claims = OrgJwtService::default()->verify(substr($header, 7));
        } catch (\Throwable) {
            return $this->userinfoTokenError();
        }

        $orgToken = OrgToken::query()->where('jti', $claims['jti'])->first();
        $user = User::query()->find($claims['user_id']);
        if ($orgToken === null || $orgToken->revoked_at !== null || ! $user instanceof User) {
            return $this->userinfoTokenError();
        }

        $orgToken->forceFill(['last_used_at' => now()])->saveQuietly();

        $scopes = $this->scopesFromClaims($claims, $orgToken);
        if (! in_array(OAuthIdentityScope::OpenId->value, $scopes, true)) {
            return response()->json([
                'error' => 'insufficient_scope',
                'error_description' => 'The access token lacks the openid scope.',
            ], 403)->withHeaders([
                'WWW-Authenticate' => 'Bearer error="insufficient_scope"',
                'Cache-Control' => 'no-store',
            ]);
        }

        $payload = [
            'sub' => (string) $user->id,
            'email_verified' => $user->email_verified_at !== null,
        ];

        if (in_array(OAuthIdentityScope::Email->value, $scopes, true)) {
            $payload['email'] = $user->email;
        }

        return response()->json($payload)->header('Cache-Control', 'no-store');
    }

    public function authorize(Request $request): Response|RedirectResponse|SymfonyResponse
    {
        try {
            $parameters = $this->authorizationParameters($request);
        } catch (ValidationException $exception) {
            return $this->invalidAuthorizationRequest($request, $exception);
        }

        if (! $request->user()) {
            return redirect()->guest(route('login'));
        }

        /** @var User $user */
        $user = $request->user();
        $team = $this->teamFor($user, $parameters['team']);

        abort_if($team === null, 403, 'Create a team first, then start the connection again from your AI tool.');

        // RUB-598: without an explicit workspace hint, members of several
        // workspaces must choose one on the consent screen. Preselecting the
        // stale session default silently bound grants (and their tokens) to
        // the wrong organization when the sign-in organization picker was the
        // only place the user chose.
        $requiresTeamChoice = ($parameters['team'] === null || $parameters['team'] === '')
            && $user->teams()->count() > 1;

        // Admission for the fallback workspace must not block the picker:
        // the grant binds the chosen workspace and re-checks admission at
        // approve time.
        if (! $requiresTeamChoice) {
            $this->abortUnlessSignInAdmitted($request, $user, $team);
        }

        $client = OAuthClient::query()->where('client_id', $parameters['client_id'])->first();
        $role = $user->teamRole($team);
        // Bot options are only offered for a workspace the session can use.
        // With the choice still open, the fallback workspace may be one the
        // session cannot be admitted to, and its bot names must not leak.
        $canInstallAsBot = TeamSignIn::admits($request, $user, $team)
            && $role instanceof TeamRole
            && $role !== TeamRole::Viewer
            && ! $user->isBot();

        $bots = $canInstallAsBot
        ? $team->members()
            ->where('is_bot', true)
            ->orderBy('name')
            ->get(['users.id', 'users.name'])
            ->map(fn (User $bot): array => [
                'id' => $bot->id,
                'name' => $bot->name,
            ])
            ->values()
            ->all()
        : [];

        // RUB-610 / A2: bots already bound through this OAuth client on the
        // workspace. Exactly one → consent can reuse silently (preselect link).
        // More than one → always ask, last-used preselected, never auto-approved.
        $connectedBots = [];
        $lastUsedBotId = null;
        if ($canInstallAsBot) {
            $installations = OAuthBotInstallation::query()
                ->where('team_id', $team->id)
                ->where('oauth_client_id', $parameters['client_id'])
                ->with('bot:id,name,is_bot')
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->get();

            $connectedBots = $installations
                ->filter(function (OAuthBotInstallation $installation) use ($team): bool {
                    $bot = $installation->getRelation('bot');

                    return $bot instanceof User
                        && $bot->isBot()
                        && $bot->belongsToTeam($team);
                })
                ->map(function (OAuthBotInstallation $installation): array {
                    /** @var User $bot */
                    $bot = $installation->getRelation('bot');

                    return [
                        'id' => $bot->id,
                        'name' => $bot->name,
                    ];
                })
                ->unique('id')
                ->values()
                ->all();

            $lastUsedBotId = $connectedBots[0]['id'] ?? null;
        }

        // A2 defaults are server-authoritative so consent and Pest share one
        // contract: exactly one → silent reuse via preselected link; more than
        // one → ask with last-used link preselected; never auto-approve.
        $preselectedBotMode = $canInstallAsBot && $connectedBots !== [] ? 'link' : 'human';
        $preselectedBotId = $preselectedBotMode === 'link' ? $lastUsedBotId : null;

        return Inertia::render('oauth/authorize', [
            'clientId' => $parameters['client_id'],
            'clientName' => $client?->client_name ?: $parameters['client_id'],
            'userName' => $user->name,
            'redirectUri' => $parameters['redirect_uri'],
            'scope' => $parameters['scope'],
            'requestedScopes' => $this->requestedScopes($parameters['scope']),
            'state' => $parameters['state'],
            'codeChallenge' => $parameters['code_challenge'],
            'codeChallengeMethod' => $parameters['code_challenge_method'],
            'resource' => $parameters['resource'],
            'consentToken' => $this->consentToken($parameters),
            // Native form POST needs the session CSRF token in the body (RUB-510).
            'csrfToken' => csrf_token(),
            'team' => $requiresTeamChoice ? null : ['id' => $team->slug, 'name' => $team->name, 'slug' => $team->slug],
            'requiresTeamChoice' => $requiresTeamChoice,
            'teams' => $user->teams()->get(['teams.id', 'teams.name', 'teams.slug'])->map(fn (Team $candidate): array => [
                'id' => $candidate->slug,
                'name' => $candidate->name,
                'slug' => $candidate->slug,
            ])->values(),
            // RUB-524: optional bot install alongside unchanged human OAuth.
            'canInstallAsBot' => $canInstallAsBot,
            'bots' => $bots,
            'connectedBots' => $connectedBots,
            'lastUsedBotId' => $lastUsedBotId,
            'preselectedBotMode' => $preselectedBotMode,
            'preselectedBotId' => $preselectedBotId,
        ]);
    }

    public function approve(Request $request): SymfonyResponse
    {
        $parameters = $this->authorizationParameters($request);

        $consentToken = $request->string('consent_token')->toString();
        if ($consentToken === '' || ! hash_equals($this->consentToken($parameters), $consentToken)) {
            throw ValidationException::withMessages([
                'consent_token' => 'This authorization request is stale or has been modified. Start the connection again.',
            ]);
        }

        $decision = $request->string('decision')->toString();

        abort_unless(in_array($decision, ['approve', 'deny'], true), 422);

        if ($decision === 'deny') {
            return $this->redirectWith($parameters['redirect_uri'], [
                'error' => 'access_denied',
                'error_description' => 'The resource owner denied the request.',
                'iss' => $this->issuer(),
                ...($parameters['state'] !== null ? ['state' => $parameters['state']] : []),
            ]);
        }

        /** @var User $user */
        $user = $request->user();
        $submittedTeam = $request->input('team');
        // RUB-598: an empty workspace never falls back to the session
        // default. The grant must bind the workspace the user chose, so a
        // missing choice is refused instead of minting for the wrong org.
        abort_if(! is_string($submittedTeam) || $submittedTeam === '', 403, 'Choose a workspace for this connection, then approve again.');
        $team = $this->teamFor($user, $submittedTeam);

        abort_if($team === null, 403, 'The selected team is not available to this account.');
        $this->abortUnlessSignInAdmitted($request, $user, $team);

        $botInstall = $this->botInstallIntentFromRequest($request, $user, $team);

        $code = Str::random(96);
        Cache::put($this->codeKey($code), [
            'user_id' => $user->id,
            'team_id' => $team->id,
            'client_id' => $parameters['client_id'],
            'redirect_uri' => $parameters['redirect_uri'],
            'code_challenge' => $parameters['code_challenge'],
            'scope' => $parameters['scope'],
            'resource' => $parameters['resource'],
            // Captured at consent: AuthKit sessions never set this, so a later
            // switch to polis can refuse the grant (RUB-482).
            'polis_proven' => TeamSignIn::provesPolisSignIn($request, $user, $team),
            // RUB-524: resolved only on token redeem so Cancel/deny never
            // creates a bot or credential.
            'bot_install' => $botInstall,
        ], now()->addMinutes(5));

        return $this->redirectWith($parameters['redirect_uri'], [
            'code' => $code,
            'iss' => $this->issuer(),
            ...($parameters['state'] !== null ? ['state' => $parameters['state']] : []),
        ]);
    }

    public function token(Request $request, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker, OrgTokenRevocationRetry $revocationRetry, ResolveOAuthBotInstallation $resolveOAuthBotInstallation): JsonResponse
    {
        $rules = [
            'grant_type' => ['required', 'string', 'in:authorization_code,refresh_token'],
            'client_id' => ['required', 'string', 'max:200'],
            'resource' => ['sometimes', 'required', 'string', 'max:2048'],
        ];
        if ($request->input('grant_type') === 'refresh_token') {
            $rules['refresh_token'] = ['required', 'string', 'max:200'];
        } else {
            $rules['code'] = ['required', 'string', 'max:200'];
            $rules['redirect_uri'] = ['required', 'string', 'max:2048'];
            $rules['code_verifier'] = ['required', 'string', 'min:43', 'max:128', 'regex:/^[A-Za-z0-9._~-]+$/'];
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->tokenError('invalid_request', 'The token request is invalid.');
        }
        $validated = $validator->validated();

        if (! $this->supportsResource($validated['resource'] ?? null)) {
            return $this->tokenError('invalid_target', 'The requested resource is not supported.');
        }

        if ($validated['grant_type'] === 'refresh_token') {
            return $this->refresh($validated, $request, $auditLogger, $tokenRevoker, $revocationRetry);
        }

        $authorization = Cache::pull($this->codeKey($validated['code']));
        if (! is_array($authorization)) {
            Log::warning('oauth.token_rejected', ['reason' => 'code_unknown_or_used', 'client_id' => $validated['client_id']]);

            return $this->tokenError('invalid_grant', 'The authorization code is invalid or expired.');
        }

        if ($authorization['client_id'] !== $validated['client_id'] || $authorization['redirect_uri'] !== $validated['redirect_uri']) {
            Log::warning('oauth.token_rejected', [
                'reason' => 'client_or_redirect_mismatch',
                'client_id' => $validated['client_id'],
                'client_matches' => $authorization['client_id'] === $validated['client_id'],
                'issued_redirect_uri' => $authorization['redirect_uri'],
                'presented_redirect_uri' => $validated['redirect_uri'],
            ]);

            return $this->tokenError('invalid_grant', 'The authorization code is not valid for this client.');
        }

        $resource = $authorization['resource'] ?? null;
        if (! $this->matchesGrantResource($validated['resource'] ?? null, $resource)) {
            return $this->tokenError('invalid_target', 'The requested resource does not match the authorization.');
        }

        if (! hash_equals($authorization['code_challenge'], $this->pkceChallenge($validated['code_verifier']))) {
            Log::warning('oauth.token_rejected', ['reason' => 'pkce_verifier_mismatch', 'client_id' => $validated['client_id']]);

            return $this->tokenError('invalid_grant', 'The code verifier is invalid.');
        }

        $consenter = User::query()->find($authorization['user_id']);
        $team = Team::query()->find($authorization['team_id']);
        $consenterRole = $consenter instanceof User && $team instanceof Team ? $consenter->teamRole($team) : null;

        if (! $consenter instanceof User || ! $team instanceof Team || ! $consenterRole instanceof TeamRole) {
            return $this->tokenError('invalid_grant', 'The authorization is no longer valid.');
        }

        $polisProven = (bool) ($authorization['polis_proven'] ?? false);
        if ($team->auth_mode === AuthMode::Polis && ! $polisProven) {
            Log::warning('oauth.token_rejected', [
                'reason' => 'authkit_grant_on_polis_team',
                'client_id' => $validated['client_id'],
                'team_id' => $team->id,
            ]);

            return $this->tokenError('invalid_grant', 'This organisation only accepts connections made through its single sign-on. Sign in with SSO and approve the connection again.');
        }

        $botInstall = is_array($authorization['bot_install'] ?? null) ? $authorization['bot_install'] : null;
        $actor = $consenter;
        $role = $consenterRole;
        $tokenKind = OrgTokenKind::Api;
        $tokenName = 'MCP OAuth ('.$authorization['client_id'].')';
        $installation = null;

        if ($botInstall !== null) {
            try {
                PlanGate::requireBotAccess($team);
            } catch (PlanGateException $exception) {
                return $this->tokenError('invalid_grant', $exception->getMessage());
            }

            try {
                $resolved = $resolveOAuthBotInstallation->handle(
                    $team,
                    $consenter,
                    (string) $authorization['client_id'],
                    $botInstall,
                );
            } catch (ValidationException $exception) {
                $message = collect($exception->errors())->flatten()->first();

                return $this->tokenError(
                    'invalid_grant',
                    is_string($message) ? $message : 'The bot install could not be completed.',
                );
            }

            $actor = $resolved['bot'];
            $role = TeamRole::Member;
            $tokenKind = OrgTokenKind::Agent;
            $tokenName = $actor->name;
            $installation = $resolved['installation'];
        }

        $scopes = $this->scopesForRole($role);
        $requestedScopes = array_values(array_filter(explode(' ', (string) $authorization['scope'])));
        if (array_diff($requestedScopes, $scopes) !== []) {
            return $this->tokenError('invalid_scope', 'The requested scope is not available to this account.');
        }

        $pendingJti = (string) Str::uuid();
        $connection = $this->createOAuthConnection($team, $actor, $validated['client_id'], $pendingJti, $requestedScopes);

        try {
            $minted = OrgJwtService::default()->mint(
                $team,
                $actor,
                $role,
                SelfHosted::mcpAccessTokenTtlSeconds(),
                $requestedScopes,
                $resource,
                actorId: "conn:{$connection->id}",
            );
        } catch (\Throwable) {
            $connection->delete();

            return $this->tokenError('server_error', 'The authorization server is not configured.');
        }

        $connection->forceFill(['credential_jti' => $minted['jti']])->saveQuietly();

        $orgToken = OrgToken::query()->create([
            'team_id' => $team->id,
            'user_id' => $actor->id,
            'mcp_connection_id' => $connection->id,
            'name' => $tokenName,
            'kind' => $tokenKind,
            'jti' => $minted['jti'],
            'role' => $role,
            'scopes' => $requestedScopes,
            'last_four' => Str::substr($minted['token'], -4),
            'expires_at' => $minted['expires_at'],
        ]);
        if ($installation instanceof OAuthBotInstallation) {
            $installation->forceFill([
                'mcp_connection_id' => $connection->id,
                'consented_by_user_id' => $consenter->id,
            ])->save();
        }
        $refreshToken = $this->createRefreshToken($team, $actor, $validated['client_id'], $requestedScopes, $connection, $polisProven, $resource)['raw'];
        $auditLogger->recordForRequest(
            $request,
            AuditEventType::TokenCreated,
            $team,
            (string) $actor->id,
            "token:{$orgToken->id}",
        );

        // Human MCP OAuth (OrgTokenKind::Api) is not a bot connect — only
        // Agent/bot installs emit bot_connected (matches OrgTokenController).
        if ($tokenKind === OrgTokenKind::Agent) {
            app(ProductAnalytics::class)->botConnected(
                $actor,
                $team,
                'oauth',
                [
                    'token_kind' => $tokenKind->value,
                    'oauth_client_id' => $validated['client_id'],
                    'actor_is_bot' => $actor->isBot(),
                ],
            );
        }

        return response()->json([
            'access_token' => $minted['token'],
            'token_type' => 'Bearer',
            'expires_in' => max(0, $minted['expires_at']->timestamp - now()->timestamp),
            'scope' => implode(' ', $requestedScopes),
            'organization' => $team->slug,
            'organization_name' => $team->name,
            'refresh_token' => $refreshToken,
            'refresh_token_expires_in' => SelfHosted::mcpRefreshTokenTtlDays() * 86400,
        ])->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    /**
     * Revoke an OAuth access or refresh token without revealing whether the
     * supplied credential was known. This is intentionally idempotent per
     * RFC 7009 so clients can safely use it during logout and recovery.
     */
    public function revoke(Request $request, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'token_type_hint' => ['nullable', 'string', 'in:access_token,refresh_token'],
            'client_id' => ['nullable', 'string', 'max:200'],
        ]);

        $rawToken = $validated['token'];
        $refreshToken = OAuthRefreshToken::query()
            ->where('token_hash', hash('sha256', $rawToken))
            ->first();

        if ($refreshToken instanceof OAuthRefreshToken) {
            $replacedByRefresh = $refreshToken->replacedByRefreshToken;
            $replacedByOrg = $refreshToken->replacedByOrgToken;
            $connection = $refreshToken->mcpConnection ?? $replacedByRefresh?->mcpConnection;
            $hasActiveGrant = $refreshToken->revoked_at === null
                || ($connection instanceof McpConnection && $connection->revoked_at === null)
                || ($replacedByRefresh instanceof OAuthRefreshToken && $replacedByRefresh->revoked_at === null)
                || ($replacedByOrg instanceof OrgToken && $replacedByOrg->revoked_at === null);

            if ($hasActiveGrant) {
                if ($connection instanceof McpConnection) {
                    $tokens = $connection->orgTokens()->where('expires_at', '>', now())->get();
                    if (! $tokenRevoker->denylistTokens($tokens)) {
                        return $this->revocationUnavailable();
                    }

                    $this->revokeConnection($connection);
                } else {
                    $tokens = $this->legacyOAuthTokens($refreshToken);
                    if (! $tokenRevoker->denylistTokens($tokens)) {
                        return $this->revocationUnavailable();
                    }

                    $this->revokeLegacyOAuthCredentials($refreshToken, $tokens);
                }
                Cache::forget($this->refreshGraceKey($refreshToken->token_hash));
                $auditLogger->recordForRequest(
                    $request,
                    AuditEventType::TokenRevoked,
                    $refreshToken->team,
                    (string) $refreshToken->user_id,
                    "oauth_refresh_token:{$refreshToken->id}",
                    'oauth.revoke',
                );
            }

            return response()->json([], 200)->header('Cache-Control', 'no-store');
        }

        $orgToken = null;
        try {
            $claims = OrgJwtService::default()->verify($rawToken);
            $orgToken = OrgToken::query()->where('jti', $claims['jti'])->first();
        } catch (\Throwable) {
            // RFC 7009 intentionally avoids credential enumeration.
        }

        if ($orgToken instanceof OrgToken && $orgToken->revoked_at === null) {
            $connection = $orgToken->mcpConnection;
            if ($connection instanceof McpConnection) {
                $tokens = $connection->orgTokens()->where('expires_at', '>', now())->get();
                if (! $tokenRevoker->denylistTokens($tokens)) {
                    return $this->revocationUnavailable();
                }

                $this->revokeConnection($connection);
            } else {
                if (! $tokenRevoker->denylistTokens([$orgToken])) {
                    return $this->revocationUnavailable();
                }

                $orgToken->forceFill(['revoked_at' => now()])->save();
                $orgToken->team->mcpConnections()
                    ->where('credential_jti', $orgToken->jti)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => now()]);
            }

            $auditLogger->recordForRequest(
                $request,
                AuditEventType::TokenRevoked,
                $orgToken->team,
                (string) $orgToken->user_id,
                "token:{$orgToken->id}",
                'oauth.revoke',
            );
        }

        return response()->json([], 200)->header('Cache-Control', 'no-store');
    }

    private function revocationUnavailable(): JsonResponse
    {
        return response()->json([
            'error' => 'server_error',
            'error_description' => 'Revocation could not be confirmed. Retry this request.',
        ], 503)->header('Cache-Control', 'no-store');
    }

    /** @param array{grant_type: string, refresh_token?: string, client_id: string, resource?: string} $validated */
    private function refresh(array $validated, Request $request, AuditLogger $auditLogger, OrgTokenRevoker $tokenRevoker, OrgTokenRevocationRetry $revocationRetry): JsonResponse
    {
        $rawRefreshToken = $validated['refresh_token'] ?? '';
        if ($rawRefreshToken === '') {
            return $this->tokenError('invalid_request', 'A refresh token is required.');
        }

        $outcome = DB::transaction(
            fn (): array => $this->rotateOrReuseRefreshToken($rawRefreshToken, $validated['client_id'], $validated['resource'] ?? null),
        );

        if ($outcome['status'] === 'replay') {
            $replayedToken = $outcome['replayed_token'];
            $replayedConnection = $outcome['replayed_connection'];
            $replayedLegacyRefreshToken = $outcome['replayed_legacy_token'];

            if ($replayedConnection instanceof McpConnection) {
                $tokens = $replayedConnection->orgTokens()->where('expires_at', '>', now())->get();
                $workerTokensDenied = $tokenRevoker->denylistTokens($tokens);

                DB::transaction(function () use ($replayedConnection, $tokens, $workerTokensDenied, $revocationRetry): void {
                    if (! $workerTokensDenied) {
                        $revocationRetry->persist($tokens);
                    }

                    $this->revokeConnection($replayedConnection);
                });
            }

            if ($replayedLegacyRefreshToken instanceof OAuthRefreshToken) {
                $tokens = $this->legacyOAuthTokens($replayedLegacyRefreshToken);
                $workerTokensDenied = $tokenRevoker->denylistTokens($tokens);
                $this->revokeLegacyOAuthCredentials($replayedLegacyRefreshToken, $tokens, retryWorkerWrite: ! $workerTokensDenied ? $revocationRetry : null);
            }

            if ($replayedToken instanceof OAuthRefreshToken) {
                Cache::forget($this->refreshGraceKey($replayedToken->token_hash));

                Log::warning('oauth.token_rejected', [
                    'reason' => 'refresh_token_replay',
                    'client_id' => $validated['client_id'],
                    'team_id' => $replayedToken->team_id,
                ]);
            }

            return $this->tokenError('invalid_grant', 'The refresh token is invalid, expired, revoked, or issued to another client.');
        }

        if ($outcome['status'] === 'resource_mismatch') {
            return $this->tokenError('invalid_target', 'The requested resource does not match the authorization.');
        }

        if ($outcome['status'] === 'grace_reused' && $outcome['grace_token'] instanceof OAuthRefreshToken && $outcome['response'] !== null) {
            Log::info('oauth.refresh_grace_reused', [
                'client_id' => $validated['client_id'],
                'team_id' => $outcome['grace_token']->team_id,
                'mcp_connection_id' => $outcome['grace_token']->mcp_connection_id,
            ]);

            return response()->json($outcome['response'])
                ->header('Cache-Control', 'no-store')
                ->header('Pragma', 'no-cache');
        }

        if ($outcome['status'] === 'polis_rejected' && $outcome['polis_rejected_token'] instanceof OAuthRefreshToken) {
            $rejectedToken = $outcome['polis_rejected_token'];
            $connection = $outcome['polis_rejected_connection'];
            $tokens = $connection instanceof McpConnection
                ? $connection->orgTokens()->where('expires_at', '>', now())->get()
                : $this->legacyOAuthTokens($rejectedToken);
            $workerTokensDenied = $tokenRevoker->denylistTokens($tokens);

            if ($connection instanceof McpConnection) {
                DB::transaction(function () use ($connection, $tokens, $workerTokensDenied, $revocationRetry): void {
                    if (! $workerTokensDenied) {
                        $revocationRetry->persist($tokens);
                    }

                    $this->revokeConnection($connection);
                });
            } else {
                $this->revokeLegacyOAuthCredentials($rejectedToken, $tokens, retryWorkerWrite: ! $workerTokensDenied ? $revocationRetry : null);
            }

            Log::warning('oauth.token_rejected', [
                'reason' => 'authkit_refresh_on_polis_team',
                'client_id' => $validated['client_id'],
                'team_id' => $rejectedToken->team_id,
            ]);

            return $this->tokenError('invalid_grant', 'This organisation only accepts connections made through its single sign-on. Sign in with SSO and approve the connection again.');
        }

        if ($outcome['status'] === 'authorization_invalid') {
            return $this->tokenError('invalid_grant', 'The authorization is no longer valid.');
        }

        if ($outcome['status'] === 'invalid_scope') {
            return $this->tokenError('invalid_scope', 'The requested scope is no longer available to this account.');
        }

        if ($outcome['status'] === 'server_error') {
            return $this->tokenError('server_error', 'The authorization server is not configured.');
        }

        if ($outcome['status'] !== 'rotated' || ! $outcome['audit_team'] instanceof Team || $outcome['audit_user_id'] === null || $outcome['audit_org_token_id'] === null || $outcome['response'] === null) {
            if ($outcome['reject_reason'] !== null) {
                Log::warning('oauth.token_rejected', [
                    'reason' => $outcome['reject_reason'],
                    ...$outcome['reject_context'],
                ]);
            }

            return $this->tokenError('invalid_grant', 'The refresh token is invalid, expired, revoked, or issued to another client.');
        }

        if ($outcome['orphaned_org_token'] instanceof OrgToken) {
            if (! $outcome['orphaned_org_token']->expires_at->isPast()) {
                $workerTokensDenied = $tokenRevoker->denylistTokens([$outcome['orphaned_org_token']]);
                if (! $workerTokensDenied) {
                    $revocationRetry->persist([$outcome['orphaned_org_token']]);
                }
            }

            Log::info('oauth.refresh_unacknowledged_rotated', [
                'client_id' => $validated['client_id'],
                'team_id' => $outcome['audit_team']->id,
                'mcp_connection_id' => $outcome['orphaned_org_token']->mcp_connection_id,
            ]);
        }

        $auditLogger->recordForRequest(
            $request,
            AuditEventType::TokenCreated,
            $outcome['audit_team'],
            (string) $outcome['audit_user_id'],
            "token:{$outcome['audit_org_token_id']}",
        );

        return response()->json($outcome['response'])
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    /**
     * @return array{
     *     status: 'invalid_grant'|'resource_mismatch'|'authorization_invalid'|'invalid_scope'|'server_error'|'grace_reused'|'replay'|'polis_rejected'|'rotated',
     *     response: array{access_token: string, token_type: string, expires_in: int, scope: string, organization: string, organization_name: string, refresh_token: string, refresh_token_expires_in: int}|null,
     *     replayed_connection: McpConnection|null,
     *     replayed_legacy_token: OAuthRefreshToken|null,
     *     replayed_token: OAuthRefreshToken|null,
     *     polis_rejected_token: OAuthRefreshToken|null,
     *     polis_rejected_connection: McpConnection|null,
     *     grace_token: OAuthRefreshToken|null,
     *     orphaned_org_token: OrgToken|null,
     *     reject_reason: string|null,
     *     reject_context: array<string, mixed>,
     *     audit_team: Team|null,
     *     audit_user_id: int|null,
     *     audit_org_token_id: int|null,
     * }
     */
    private function rotateOrReuseRefreshToken(string $rawRefreshToken, string $clientId, ?string $resource): array
    {
        $base = [
            'status' => 'invalid_grant',
            'response' => null,
            'replayed_connection' => null,
            'replayed_legacy_token' => null,
            'replayed_token' => null,
            'polis_rejected_token' => null,
            'polis_rejected_connection' => null,
            'grace_token' => null,
            'orphaned_org_token' => null,
            'reject_reason' => null,
            'reject_context' => [],
            'audit_team' => null,
            'audit_user_id' => null,
            'audit_org_token_id' => null,
        ];

        $stored = OAuthRefreshToken::query()
            ->where('token_hash', hash('sha256', $rawRefreshToken))
            ->lockForUpdate()
            ->first();

        if (! $stored instanceof OAuthRefreshToken) {
            return [
                ...$base,
                'reject_reason' => 'refresh_token_unknown',
                'reject_context' => ['client_id' => $clientId],
            ];
        }

        if ($stored->client_id === $clientId && ! $this->matchesGrantResource($resource, $stored->resource)) {
            return [...$base, 'status' => 'resource_mismatch'];
        }

        $unacknowledgedRecovery = false;
        $successorRefreshToken = null;
        $successorOrgToken = null;

        if ($stored->revoked_at !== null) {
            $connection = $stored->mcpConnection()->lockForUpdate()->first();
            $successorRefreshToken = $stored->replaced_by_refresh_token_id !== null
                ? OAuthRefreshToken::query()->whereKey($stored->replaced_by_refresh_token_id)->lockForUpdate()->first()
                : null;
            $successorOrgToken = $stored->replaced_by_org_token_id !== null
                ? OrgToken::query()->whereKey($stored->replaced_by_org_token_id)->lockForUpdate()->first()
                : null;
            $effectiveConnection = $connection ?? $successorRefreshToken?->mcpConnection()->lockForUpdate()->first();

            if ($this->isEligibleForRefreshGrace($stored, $effectiveConnection, $clientId, $successorRefreshToken, $successorOrgToken)) {
                $cached = $this->readRefreshGracePayload($stored->token_hash);
                if ($cached !== null) {
                    if (! $effectiveConnection instanceof McpConnection && ! OrgToken::query()->where('jti', $cached['jti'])->whereNull('revoked_at')->exists()) {
                        return [
                            ...$base,
                            'reject_reason' => 'refresh_grace_token_revoked',
                            'reject_context' => [
                                'client_id' => $clientId,
                                'team_id' => $stored->team_id,
                                'mcp_connection_id' => $stored->mcp_connection_id,
                            ],
                        ];
                    }

                    return [
                        ...$base,
                        'status' => 'grace_reused',
                        'grace_token' => $stored,
                        'response' => [
                            'access_token' => $cached['access_token'],
                            'token_type' => 'Bearer',
                            'expires_in' => max(0, $cached['expires_at'] - now()->timestamp),
                            'scope' => $cached['scope'],
                            'organization' => $cached['organization'],
                            'organization_name' => $cached['organization_name'],
                            'refresh_token' => $cached['refresh_token'],
                            'refresh_token_expires_in' => $cached['refresh_token_expires_in'],
                        ],
                    ];
                }

                if (! $this->hasUnacknowledgedSuccessor($stored, $effectiveConnection, $clientId, $successorRefreshToken, $successorOrgToken)) {
                    return [
                        ...$base,
                        'reject_reason' => 'refresh_grace_cache_miss',
                        'reject_context' => [
                            'client_id' => $clientId,
                            'team_id' => $stored->team_id,
                            'mcp_connection_id' => $stored->mcp_connection_id,
                        ],
                    ];
                }
            }

            if ($this->hasUnacknowledgedSuccessor($stored, $effectiveConnection, $clientId, $successorRefreshToken, $successorOrgToken)) {
                $unacknowledgedRecovery = true;
                $connection = $effectiveConnection;
            } elseif ($connection instanceof McpConnection) {
                return [
                    ...$base,
                    'status' => 'replay',
                    'replayed_connection' => $connection,
                    'replayed_token' => $stored,
                ];
            } else {
                return [
                    ...$base,
                    'status' => 'replay',
                    'replayed_legacy_token' => $stored,
                    'replayed_token' => $stored,
                ];
            }
        } else {
            if ($stored->client_id !== $clientId || $stored->isExpired()) {
                return [
                    ...$base,
                    'reject_reason' => $stored->client_id !== $clientId ? 'refresh_client_mismatch' : 'refresh_token_expired',
                    'reject_context' => [
                        'client_id' => $clientId,
                        'team_id' => $stored->team_id,
                        'mcp_connection_id' => $stored->mcp_connection_id,
                    ],
                ];
            }

            $connection = $stored->mcpConnection()->lockForUpdate()->first();
            if ($connection instanceof McpConnection && ($connection->isRevoked() || $connection->isExpired())) {
                return [
                    ...$base,
                    'reject_reason' => $connection->isRevoked() ? 'mcp_connection_revoked' : 'mcp_connection_expired',
                    'reject_context' => [
                        'client_id' => $clientId,
                        'team_id' => $stored->team_id,
                        'mcp_connection_id' => $connection->id,
                    ],
                ];
            }
        }

        $user = $stored->user;
        $team = $stored->team;
        $role = $user->teamRole($team);
        if (! $role instanceof TeamRole) {
            return [...$base, 'status' => 'authorization_invalid'];
        }

        if ($team->auth_mode === AuthMode::Polis && ! $stored->polis_proven) {
            $stored->forceFill(['revoked_at' => $stored->revoked_at ?? now()])->save();

            return [
                ...$base,
                'status' => 'polis_rejected',
                'polis_rejected_token' => $stored,
                'polis_rejected_connection' => $connection,
            ];
        }

        $scopes = array_values(array_intersect($stored->scopes, $this->scopesForRole($role)));
        if ($scopes === []) {
            return [...$base, 'status' => 'invalid_scope'];
        }

        try {
            $minted = OrgJwtService::default()->mint(
                $team,
                $user,
                $role,
                SelfHosted::mcpAccessTokenTtlSeconds(),
                $scopes,
                $stored->resource,
                actorId: $connection instanceof McpConnection ? "conn:{$connection->id}" : null,
            );
        } catch (\Throwable) {
            return [...$base, 'status' => 'server_error'];
        }

        $orphanedOrgToken = null;
        if ($unacknowledgedRecovery && $successorRefreshToken instanceof OAuthRefreshToken && $successorOrgToken instanceof OrgToken) {
            $successorRefreshToken->forceFill(['revoked_at' => now()])->save();
            $successorOrgToken->forceFill(['revoked_at' => now()])->saveQuietly();
            $orphanedOrgToken = $successorOrgToken;
        }

        $isBotActor = $user->isBot();
        $orgToken = OrgToken::query()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => $isBotActor ? $user->name : 'MCP OAuth ('.$clientId.')',
            'kind' => $isBotActor ? OrgTokenKind::Agent : OrgTokenKind::Api,
            'jti' => $minted['jti'],
            'role' => $role,
            'scopes' => $scopes,
            'last_four' => Str::substr($minted['token'], -4),
            'expires_at' => $minted['expires_at'],
        ]);

        if ($connection instanceof McpConnection) {
            $connection->forceFill([
                'credential_jti' => $minted['jti'],
                'scopes' => $scopes,
                'last_used_at' => now(),
            ])->saveQuietly();
        } else {
            $connection = $this->createOAuthConnection($team, $user, $clientId, $minted['jti'], $scopes);
        }

        $orgToken->forceFill(['mcp_connection_id' => $connection->id])->saveQuietly();
        $newRefreshToken = $this->createRefreshToken($team, $user, $clientId, $scopes, $connection, $stored->polis_proven, $stored->resource);

        $stored->forceFill([
            'revoked_at' => $stored->revoked_at ?? now(),
            'last_used_at' => now(),
            'replaced_by_refresh_token_id' => $newRefreshToken['model']->id,
            'replaced_by_org_token_id' => $orgToken->id,
            'unacknowledged_recovery_count' => $unacknowledgedRecovery
                ? $stored->unacknowledged_recovery_count + 1
                : $stored->unacknowledged_recovery_count,
        ])->save();

        $refreshTokenExpiresIn = SelfHosted::mcpRefreshTokenTtlDays() * 86400;
        $scopeString = implode(' ', $scopes);

        Cache::put(
            $this->refreshGraceKey($stored->token_hash),
            Crypt::encryptString(json_encode([
                'access_token' => $minted['token'],
                'jti' => $minted['jti'],
                'expires_at' => $minted['expires_at']->timestamp,
                'scope' => $scopeString,
                'organization' => $team->slug,
                'organization_name' => $team->name,
                'refresh_token' => $newRefreshToken['raw'],
                'refresh_token_expires_in' => $refreshTokenExpiresIn,
            ], JSON_THROW_ON_ERROR)),
            now()->addSeconds(self::REFRESH_GRACE_WINDOW_SECONDS + self::REFRESH_GRACE_CACHE_BUFFER_SECONDS),
        );

        return [
            ...$base,
            'status' => 'rotated',
            'orphaned_org_token' => $orphanedOrgToken,
            'audit_team' => $team,
            'audit_user_id' => $user->id,
            'audit_org_token_id' => $orgToken->id,
            'response' => [
                'access_token' => $minted['token'],
                'token_type' => 'Bearer',
                'expires_in' => max(0, $minted['expires_at']->timestamp - now()->timestamp),
                'scope' => $scopeString,
                'organization' => $team->slug,
                'organization_name' => $team->name,
                'refresh_token' => $newRefreshToken['raw'],
                'refresh_token_expires_in' => $refreshTokenExpiresIn,
            ],
        ];
    }

    private function isEligibleForRefreshGrace(
        OAuthRefreshToken $stored,
        ?McpConnection $connection,
        string $clientId,
        ?OAuthRefreshToken $successorRefreshToken = null,
        ?OrgToken $successorOrgToken = null,
    ): bool {
        if ($stored->client_id !== $clientId || $stored->last_used_at === null || $stored->isExpired()) {
            return false;
        }

        if (now()->timestamp > $stored->last_used_at->timestamp + self::REFRESH_GRACE_WINDOW_SECONDS) {
            return false;
        }

        if ($connection instanceof McpConnection && ($connection->isRevoked() || $connection->isExpired())) {
            return false;
        }

        // Once the successor refresh token has been used or revoked (for
        // example, rotated to RT_3 or explicitly revoked), stop serving the
        // old cached pair so replaying RT_1 triggers replay revocation.
        if ($successorRefreshToken instanceof OAuthRefreshToken && ($successorRefreshToken->revoked_at !== null || $successorRefreshToken->last_used_at !== null)) {
            return false;
        }

        if ($successorOrgToken instanceof OrgToken && $successorOrgToken->revoked_at !== null) {
            return false;
        }

        $user = $stored->user;
        $team = $stored->team;
        if (! $user->teamRole($team) instanceof TeamRole) {
            return false;
        }

        return ! ($team->auth_mode === AuthMode::Polis && ! $stored->polis_proven);
    }

    /**
     * Determine whether a previously rotated refresh token's successor pair
     * (`RT_new` and `AT_new`) was never used by the client (for example, the
     * client disconnected before reading the refresh response). When true, the
     * server can safely revoke the orphaned pair and issue a fresh one instead
     * of permanently revoking the MCP connection.
     */
    private function hasUnacknowledgedSuccessor(
        OAuthRefreshToken $stored,
        ?McpConnection $connection,
        string $clientId,
        ?OAuthRefreshToken $successorRefreshToken,
        ?OrgToken $successorOrgToken,
    ): bool {
        if ($stored->client_id !== $clientId || $stored->revoked_at === null || $stored->last_used_at === null || $stored->isExpired()) {
            return false;
        }

        if (now()->timestamp > $stored->revoked_at->timestamp + self::UNACKNOWLEDGED_RECOVERY_WINDOW_SECONDS) {
            return false;
        }

        if ($stored->unacknowledged_recovery_count >= self::MAX_UNACKNOWLEDGED_RECOVERIES) {
            return false;
        }

        if ($connection instanceof McpConnection && ($connection->isRevoked() || $connection->isExpired())) {
            return false;
        }

        if (! $successorRefreshToken instanceof OAuthRefreshToken || ! $successorOrgToken instanceof OrgToken) {
            return false;
        }

        if ($successorRefreshToken->revoked_at !== null || $successorRefreshToken->last_used_at !== null || $successorRefreshToken->isExpired()) {
            return false;
        }

        return $successorOrgToken->revoked_at === null && $successorOrgToken->last_used_at === null;
    }

    /**
     * @return array{access_token: string, jti: string, expires_at: int, scope: string, organization: string, organization_name: string, refresh_token: string, refresh_token_expires_in: int}|null
     */
    private function readRefreshGracePayload(string $tokenHash): ?array
    {
        $encrypted = Cache::get($this->refreshGraceKey($tokenHash));
        if (! is_string($encrypted)) {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (
            ! is_array($decoded)
            || ! is_string($decoded['access_token'] ?? null)
            || ! is_string($decoded['jti'] ?? null)
            || ! is_int($decoded['expires_at'] ?? null)
            || ! is_string($decoded['scope'] ?? null)
            || ! is_string($decoded['organization'] ?? null)
            || ! is_string($decoded['organization_name'] ?? null)
            || ! is_string($decoded['refresh_token'] ?? null)
            || ! is_int($decoded['refresh_token_expires_in'] ?? null)
        ) {
            return null;
        }

        return [
            'access_token' => $decoded['access_token'],
            'jti' => $decoded['jti'],
            'expires_at' => $decoded['expires_at'],
            'scope' => $decoded['scope'],
            'organization' => $decoded['organization'],
            'organization_name' => $decoded['organization_name'],
            'refresh_token' => $decoded['refresh_token'],
            'refresh_token_expires_in' => $decoded['refresh_token_expires_in'],
        ];
    }

    private function refreshGraceKey(string $tokenHash): string
    {
        return 'oauth:refresh-grace:'.$tokenHash;
    }

    /**
     * @param  list<string>  $scopes
     * @return array{raw: string, model: OAuthRefreshToken}
     */
    private function createRefreshToken(Team $team, User $user, string $clientId, array $scopes, ?McpConnection $connection = null, bool $polisProven = false, ?string $resource = null): array
    {
        $rawToken = Str::random(96);

        $model = OAuthRefreshToken::query()->create([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'mcp_connection_id' => $connection?->id,
            'client_id' => $clientId,
            'token_hash' => hash('sha256', $rawToken),
            'scopes' => $scopes,
            'polis_proven' => $polisProven,
            'resource' => $resource,
            'expires_at' => now()->addDays(SelfHosted::mcpRefreshTokenTtlDays()),
        ]);

        return [
            'raw' => $rawToken,
            'model' => $model,
        ];
    }

    /** @param list<string> $scopes */
    private function createOAuthConnection(Team $team, User $user, string $clientId, string $credentialJti, array $scopes): McpConnection
    {
        $clientName = OAuthClient::query()
            ->where('client_id', $clientId)
            ->value('client_name') ?? $clientId;
        $connectionName = $user->isBot()
            ? $user->name
            : $clientName.' MCP';
        $connection = new McpConnection;
        $connection->forceFill([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'name' => $connectionName,
            'client_name' => $clientName,
            'transport' => 'streamable-http',
            'credential_jti' => $credentialJti,
            'scopes' => $scopes,
            'last_used_at' => now(),
        ])->save();

        return $connection;
    }

    private function revokeConnection(McpConnection $connection): void
    {
        $connection->forceFill(['revoked_at' => $connection->revoked_at ?? now()])->saveQuietly();
        $connection->oauthRefreshTokens()->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $connection->orgTokens()->whereNull('revoked_at')->get()->each(function (OrgToken $orgToken): void {
            $orgToken->forceFill(['revoked_at' => now()])->saveQuietly();
        });
    }

    /** @return Collection<int, OrgToken> */
    private function legacyOAuthTokens(OAuthRefreshToken $refreshToken): Collection
    {
        return OrgToken::query()
            ->where('team_id', $refreshToken->team_id)
            ->where('user_id', $refreshToken->user_id)
            ->where('name', 'MCP OAuth ('.$refreshToken->client_id.')')
            ->where('expires_at', '>', now())
            ->get();
    }

    /**
     * Revoke credentials for pre-connection OAuth rows that have no connection
     * foreign key. The optional retry writer is used only for refresh replay.
     *
     * @param  Collection<int, OrgToken>  $tokens
     */
    private function revokeLegacyOAuthCredentials(OAuthRefreshToken $refreshToken, Collection $tokens, ?OrgTokenRevocationRetry $retryWorkerWrite = null): void
    {
        DB::transaction(function () use ($refreshToken, $tokens, $retryWorkerWrite): void {
            if ($retryWorkerWrite instanceof OrgTokenRevocationRetry) {
                $retryWorkerWrite->persist($tokens);
            }

            $revokedAt = now();
            $refreshToken->forceFill(['revoked_at' => $refreshToken->revoked_at ?? $revokedAt])->saveQuietly();

            if ($tokens->isNotEmpty()) {
                $jtiValues = $tokens->pluck('jti')->all();

                OrgToken::query()
                    ->whereIn('id', $tokens->modelKeys())
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $revokedAt]);

                McpConnection::query()
                    ->where('team_id', $refreshToken->team_id)
                    ->where('user_id', $refreshToken->user_id)
                    ->whereIn('credential_jti', $jtiValues)
                    ->whereNull('revoked_at')
                    ->update(['revoked_at' => $revokedAt]);
            }

            OAuthRefreshToken::query()
                ->where('team_id', $refreshToken->team_id)
                ->where('user_id', $refreshToken->user_id)
                ->where('client_id', $refreshToken->client_id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $revokedAt]);
        });
    }

    private function matchesGrantResource(?string $requested, ?string $granted): bool
    {
        // Existing clients can send the legacy resource on grants issued
        // before the authorization server started recording it.
        return $requested === null || $requested === ($granted ?? url('/mcp'));
    }

    /** @phpstan-assert-if-true string|null $resource */
    private function supportsResource(mixed $resource): bool
    {
        return $resource === null || in_array($resource, [url('/mcp'), url('/mcp/chatgpt')], true);
    }

    /**
     * RUB-652: a broken connect link used to bounce back to the previous page
     * with a hidden session error. Show an explanation instead. The page never
     * redirects to the requested redirect URI, which is exactly what failed
     * validation.
     */
    private function invalidAuthorizationRequest(Request $request, ValidationException $exception): SymfonyResponse
    {
        $errors = $exception->errors();
        $field = array_key_first($errors);

        return Inertia::render('oauth/invalid-request', [
            'field' => $field,
            'detail' => $errors[$field][0] ?? null,
        ])->toResponse($request)->setStatusCode(400);
    }

    /** @return array{client_id: string, redirect_uri: string, scope: string, state: string|null, code_challenge: string, code_challenge_method: string, resource: string|null, team: string|null} */
    private function authorizationParameters(Request $request): array
    {
        $resource = $request->input('resource');
        if (! $this->supportsResource($resource)) {
            throw ValidationException::withMessages(['resource' => 'The requested resource is not supported.']);
        }

        $parameters = [
            'resource' => $resource,
            'client_id' => $request->string('client_id')->toString(),
            'redirect_uri' => $request->string('redirect_uri')->toString(),
            'scope' => trim($request->string('scope')->toString()),
            'state' => $request->string('state')->toString() ?: null,
            'code_challenge' => $request->string('code_challenge')->toString(),
            'code_challenge_method' => $request->string('code_challenge_method')->toString(),
            'team' => $request->has('team') ? $request->string('team')->toString() : null,
        ];

        if ($request->string('response_type')->toString() !== 'code') {
            throw ValidationException::withMessages(['response_type' => $request->string('response_type')->toString() === '' ? 'The link is missing the details an AI tool sends when it starts a connection.' : 'Only the authorization code flow is supported.']);
        }

        if ($parameters['client_id'] === '' || $parameters['code_challenge'] === '' || $parameters['code_challenge_method'] !== 'S256') {
            throw ValidationException::withMessages(['code_challenge' => 'A S256 PKCE challenge is required.']);
        }

        $client = OAuthClient::query()->where('client_id', $parameters['client_id'])->first();

        if (! $client instanceof OAuthClient || ! in_array($parameters['redirect_uri'], $client->redirect_uris, true)) {
            throw ValidationException::withMessages(['redirect_uri' => $client instanceof OAuthClient ? 'The redirect URI is not allowed.' : 'This app is not registered with Artfct.']);
        }

        if (! $this->isAllowedRedirectUri($parameters['redirect_uri'])) {
            throw ValidationException::withMessages(['redirect_uri' => 'The redirect URI is not allowed.']);
        }

        $scopes = array_values(array_filter(explode(' ', $parameters['scope'])));
        if ($scopes === [] || array_diff($scopes, OAuthIdentityScope::withMcpScopes()) !== []) {
            throw ValidationException::withMessages(['scope' => 'The requested scope is not supported.']);
        }

        return $parameters;
    }

    /**
     * A `polis` team admits consent only from a session that signed in through its
     * Polis IdP (RUB-458). Token and refresh carry no session, so they check
     * `polis_proven` on the stored grant instead (RUB-482).
     */
    private function abortUnlessSignInAdmitted(Request $request, User $user, Team $team): void
    {
        abort_unless(TeamSignIn::admits($request, $user, $team), 403, "This organisation only accepts sign-in through its single sign-on. Sign in with your organisation's SSO to continue.");
    }

    private function teamFor(User $user, ?string $team): ?Team
    {
        if ($team !== null && $team !== '') {
            return $user->teams()->where('teams.slug', $team)->first();
        }

        return $user->currentTeam ?? $user->personalTeam() ?? $user->teams()->first();
    }

    /**
     * A registered redirect URI is still checked here because PHP and the WHATWG
     * parser that browsers use disagree about some authorities: for
     * `http://evil.example\@127.0.0.1/cb` PHP reports host 127.0.0.1 while a
     * browser navigates to evil.example, and the authorization code follows the
     * browser. Anything the two can read differently is refused outright.
     */
    private function isAllowedRedirectUri(string $redirectUri): bool
    {
        $parts = parse_url($redirectUri);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        // Refuse anything PHP and a browser can read differently, and anything
        // with no legitimate place in a redirect target. A raw backslash or a
        // control character lets the two disagree about the destination, and
        // userinfo and fragments are never valid here (RFC 6749 section 3.1.2
        // forbids fragments outright). The userinfo test is deliberately
        // per-key: requiring all three keys was an && in disguise, so a URI
        // carrying only `user` slipped past it.
        if (str_contains($redirectUri, '\\') || preg_match('/[\x00-\x20\x7f]/', $redirectUri) === 1) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        if ($parts['scheme'] === 'https') {
            return true;
        }

        if ($parts['scheme'] === 'http'
            && in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]', '::1'], true)) {
            return true;
        }

        // Exact Cursor / Grok Bot desktop custom-scheme callback used in DCR.
        return $redirectUri === self::CURSOR_MCP_REDIRECT_URI;
    }

    /**
     * Parse optional bot-install fields from consent. Missing / "human" keeps
     * the historical human OAuth path. Bot create/link is deferred until token
     * redeem so Cancel never orphans a bot (RUB-524).
     *
     * @return array{mode: 'create'|'link', bot_name: ?string, bot_id: ?int}|null
     */
    private function botInstallIntentFromRequest(Request $request, User $user, Team $team): ?array
    {
        $mode = $request->string('bot_mode')->toString();
        if ($mode === '' || $mode === 'human') {
            return null;
        }

        $role = $user->teamRole($team);
        if (! $role instanceof TeamRole || $role === TeamRole::Viewer || $user->isBot()) {
            throw ValidationException::withMessages([
                'bot_mode' => 'Only a human teammate with write access can connect a bot for this team.',
            ]);
        }

        if ($mode === 'create') {
            $botName = trim($request->string('bot_name')->toString());
            if ($botName === '' || mb_strlen($botName) > 80) {
                throw ValidationException::withMessages([
                    'bot_name' => 'Give the bot a name between 1 and 80 characters.',
                ]);
            }

            return [
                'mode' => 'create',
                'bot_name' => $botName,
                'bot_id' => null,
            ];
        }

        if ($mode === 'link') {
            $botId = $request->integer('bot_id');
            if ($botId < 1) {
                throw ValidationException::withMessages([
                    'bot_id' => 'Choose an existing bot teammate to link.',
                ]);
            }

            $bot = User::query()->find($botId);
            if (! $bot instanceof User || ! $bot->isBot() || ! $bot->belongsToTeam($team)) {
                throw ValidationException::withMessages([
                    'bot_id' => 'That bot is not on this team.',
                ]);
            }

            return [
                'mode' => 'link',
                'bot_name' => null,
                'bot_id' => $bot->id,
            ];
        }

        throw ValidationException::withMessages([
            'bot_mode' => 'Choose whether to connect as yourself, create a bot, or link an existing bot.',
        ]);
    }

    private function codeKey(string $code): string
    {
        return 'oauth:authorization-code:'.hash('sha256', $code);
    }

    /**
     * Bind the approval form to the exact OAuth request shown on the consent
     * screen, preventing client, redirect, scope, or PKCE parameter tampering.
     * The token contains no request data and is safe to render as a form value.
     *
     * @param  array{client_id: string, redirect_uri: string, scope: string, state: string|null, code_challenge: string, code_challenge_method: string, resource: string|null, team: string|null}  $parameters
     */
    private function consentToken(array $parameters): string
    {
        $payload = json_encode([
            'client_id' => $parameters['client_id'],
            'redirect_uri' => $parameters['redirect_uri'],
            'scope' => $parameters['scope'],
            'state' => $parameters['state'],
            'code_challenge' => $parameters['code_challenge'],
            'code_challenge_method' => $parameters['code_challenge_method'],
            ...($parameters['resource'] === null ? [] : ['resource' => $parameters['resource']]),
        ], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * The consent screen renders the requested scopes from the server's own
     * scope definitions, so the wording and the risk marking cannot drift
     * from the scopes this server actually supports.
     *
     * @return list<array{value: string, label: string, risk: string}>
     */
    private function requestedScopes(string $scope): array
    {
        $requested = [];

        foreach (array_filter(explode(' ', $scope)) as $value) {
            $identity = OAuthIdentityScope::tryFrom($value);
            if ($identity instanceof OAuthIdentityScope) {
                $requested[] = [
                    'value' => $identity->value,
                    'label' => $identity->label(),
                    'risk' => $identity->risk()->value,
                ];

                continue;
            }

            $scopeCase = McpScope::from($value);

            $requested[] = [
                'value' => $scopeCase->value,
                'label' => $scopeCase->label(),
                'risk' => $scopeCase->risk()->value,
            ];
        }

        return $requested;
    }

    /**
     * MCP scopes the role may grant, plus identity scopes (openid/email)
     * which every role may grant when a client requests them.
     *
     * @return list<string>
     */
    private function scopesForRole(TeamRole $role): array
    {
        return [...McpScope::forRole($role), ...OAuthIdentityScope::values()];
    }

    /**
     * @param  array{jti: string, user_id: string, scope?: string}  $claims
     * @return list<string>
     */
    private function scopesFromClaims(array $claims, OrgToken $orgToken): array
    {
        if (isset($claims['scope']) && $claims['scope'] !== '') {
            return array_values(array_filter(explode(' ', $claims['scope'])));
        }

        return array_values(array_filter(
            $orgToken->scopes ?? [],
            static fn (string $scope): bool => $scope !== '',
        ));
    }

    private function userinfoTokenError(): JsonResponse
    {
        return response()->json(['error' => 'invalid_token'], 401)->withHeaders([
            'WWW-Authenticate' => 'Bearer error="invalid_token"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @param array<string, string> $parameters */
    /**
     * Send the browser to the client's redirect URI.
     *
     * The consent form posts as a normal browser navigation (RUB-510), so this
     * is usually a cross-origin 302. If a client still posts with Inertia
     * headers, `Inertia::location` answers 409 + X-Inertia-Location instead —
     * an XHR cannot follow a redirect to another origin.
     *
     * @param  array<string, string|null>  $parameters
     */
    private function redirectWith(string $redirectUri, array $parameters): SymfonyResponse
    {
        $separator = str_contains($redirectUri, '?') ? '&' : '?';

        return Inertia::location($redirectUri.$separator.http_build_query($parameters));
    }

    private function tokenError(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], 400)
            ->header('Cache-Control', 'no-store')
            ->header('Pragma', 'no-cache');
    }

    /**
     * Find a client registered earlier with exactly this metadata.
     *
     * @param  list<string>  $redirectUris
     * @param  list<string>  $grantTypes
     * @param  list<string>  $responseTypes
     */
    private function findMatchingClient(string $name, array $redirectUris, array $grantTypes, array $responseTypes): ?OAuthClient
    {
        $normalise = static function (array $values): array {
            $values = array_values($values);
            sort($values);

            return $values;
        };

        return OAuthClient::query()
            ->where('client_name', $name)
            ->latest('id')
            ->limit(100)
            ->get()
            ->first(fn (OAuthClient $candidate): bool => $normalise($candidate->redirect_uris) === $normalise($redirectUris)
                && $normalise($candidate->grant_types ?? []) === $normalise($grantTypes)
                && $normalise($candidate->response_types ?? []) === $normalise($responseTypes));
    }

    private function registrationError(string $description): JsonResponse
    {
        return response()->json([
            'error' => 'invalid_client_metadata',
            'error_description' => $description,
        ], 400)->header('Cache-Control', 'no-store')->header('Pragma', 'no-cache');
    }

    private function issuer(): string
    {
        $issuer = rtrim((string) (config('services.oauth.issuer') ?: config('services.org_jwt.issuer')), '/');

        return $issuer !== '' ? $issuer : url('/');
    }
}
