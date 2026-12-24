<?php

namespace App\Http\Middleware;

use App\Enums\AuditEventType;
use App\Enums\McpScope;
use App\Enums\TeamRole;
use App\Models\McpConnection;
use App\Models\OrgToken;
use App\Models\Team;
use App\Models\User;
use App\Services\Auth\OrgJwtService;
use App\Services\Billing\PlanGate;
use App\Services\Billing\PlanGateException;
use App\Services\Governance\AuditLogger;
use App\Support\SelfHosted;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates `/api/search` (spec 13) against an org token's bearer JWT,
 * resolving the org strictly from the credential — DoD: "Search runs
 * strictly within the caller's org, resolved from the credential, never
 * from a parameter." A missing/invalid/revoked token is 401, never a
 * silent fallback to some default org.
 */
class AuthenticateOrgToken
{
    public function handle(Request $request, Closure $next, ?string $client = null): Response
    {
        $header = $request->header('Authorization', '');
        if ($client === 'chatgpt' && ! $request->headers->has('Authorization') && (
            in_array($request->json('method'), ['initialize', 'notifications/initialized', 'ping', 'tools/list'], true)
            || ($request->json('method') === 'tools/call' && $request->json('params.name') === 'get_connection')
        )) {
            $response = $next($request);
            // Anonymous discovery cannot establish a credential-bound session.
            $response->headers->remove('MCP-Session-Id');

            return $response;
        }

        if (! str_starts_with($header, 'Bearer ')) {
            return response()->json(['error' => 'Missing bearer token'], 401);
        }

        $token = substr($header, strlen('Bearer '));

        try {
            $claims = OrgJwtService::default()->verify($token);
        } catch (\Throwable) {
            return response()->json(['error' => 'Invalid token'], 401);
        }

        $resource = $claims['resource'] ?? null;
        if (($client === 'chatgpt' || ($request->is('mcp') && $resource !== null)) && $resource !== url($request->path())) {
            return response()->json(['error' => 'Invalid token resource'], 401);
        }

        if (! isset($claims['scope'])) {
            $claims['scope'] = McpScope::claimForRole(TeamRole::tryFrom($claims['role']));
        }

        $orgToken = OrgToken::query()->where('jti', $claims['jti'])->first();
        if ($orgToken !== null && $orgToken->revoked_at !== null) {
            return response()->json(['error' => 'Token revoked'], 401);
        }

        if ($orgToken !== null && $orgToken->expires_at->isPast()) {
            return response()->json(['error' => 'Token expired'], 401);
        }

        if ($request->is('mcp', 'mcp/chatgpt')) {
            $connection = $this->resolveHostedConnection($claims, $orgToken);

            if ($connection?->revoked_at !== null) {
                return response()->json(['error' => 'MCP connection revoked'], 401);
            }

            if ($connection?->isExpired()) {
                return response()->json(['error' => 'MCP connection expired'], 401);
            }
        }

        $team = Team::query()->where('slug', $claims['org_id'])->first();
        if ($team === null) {
            return response()->json(['error' => 'Unknown org'], 401);
        }

        if ($orgToken !== null) {
            $orgToken->forceFill(['last_used_at' => now()])->saveQuietly();
            $request->attributes->set('org_token', $orgToken);

            if ($orgToken->isAgent()) {
                $request->attributes->set('agent_token_name', $orgToken->name);
            }
        }

        $actorUser = User::query()->whereKey((int) $claims['user_id'])->first();
        if ($actorUser?->is_bot === true) {
            $request->attributes->set('agent_token_name', $actorUser->name);
            $request->attributes->set('actor_is_bot', true);
        }

        if (PlanGate::isBotCredential($orgToken, $actorUser)) {
            try {
                PlanGate::requireBotAccess($team);
            } catch (PlanGateException $exception) {
                return $this->botPlanRequiredResponse($request, $exception);
            }
        }

        if ($request->is('mcp', 'mcp/chatgpt')) {
            $this->syncHostedConnection($request, $claims, $team, app(AuditLogger::class), $orgToken);
        }

        $request->attributes->set('org_jwt_team', $team);
        $request->attributes->set('org_jwt_claims', $claims);

        if ($request->is('mcp', 'mcp/chatgpt')) {
            $sessionError = $this->validateMcpSession($request, $claims);

            if ($sessionError !== null) {
                return $sessionError;
            }
        }

        $response = $next($request);

        if ($request->is('mcp', 'mcp/chatgpt')
            && $request->input('method') === 'initialize'
            && $response->isSuccessful()) {
            $this->registerMcpSession($request, $response, $claims);
        }

        return $response;
    }

    /**
     * @param  array{jti: string, org_id: string}  $claims
     */
    private function registerMcpSession(Request $request, Response $response, array $claims): void
    {
        $connection = $request->attributes->get('mcp_connection');

        if (! $connection instanceof McpConnection) {
            return;
        }

        $decoded = json_decode((string) $response->getContent(), true);

        if (! is_array($decoded) || ! array_key_exists('result', $decoded) || array_key_exists('error', $decoded)) {
            return;
        }

        $existing = $response->headers->get('MCP-Session-Id');
        $sessionId = is_string($existing) && trim($existing) !== '' ? trim($existing) : (string) Str::uuid();
        $response->headers->set('MCP-Session-Id', $sessionId);

        $protocolVersion = is_string($decoded['result']['protocolVersion'] ?? null)
            ? $decoded['result']['protocolVersion']
            : (is_string($request->input('params.protocolVersion')) ? $request->input('params.protocolVersion') : null);

        Cache::put(
            'mcp-session:'.$sessionId,
            [
                'connection_public_id' => $connection->public_id,
                'org_id' => $claims['org_id'],
                'protocol_version' => $protocolVersion,
            ],
            now()->addMinutes(SelfHosted::mcpSessionTtlMinutes()),
        );
    }

    private function botPlanRequiredResponse(Request $request, PlanGateException $exception): Response
    {
        $payload = [
            'errorCode' => 'plan_required',
            'message' => $exception->getMessage(),
            'retryable' => false,
            'nextAction' => 'upgrade_plan',
        ];

        if ($request->is('mcp', 'mcp/chatgpt')) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => $request->input('id'),
                'error' => [
                    'code' => -32003,
                    'message' => $exception->getMessage(),
                    'data' => [
                        'artfct' => [
                            'errorCode' => 'plan_required',
                            'retryable' => false,
                            'nextAction' => 'upgrade_plan',
                        ],
                    ],
                ],
            ], 403);
        }

        return response()->json($payload, 403);
    }

    /**
     * Session IDs correlate requests but never authenticate them. A session
     * presented through a different MCP connection, or after its registry
     * entry has expired, must be re-initialized instead of being accepted.
     *
     * @param  array{jti: string, org_id: string}  $claims
     */
    private function validateMcpSession(Request $request, array $claims): ?Response
    {
        $sessionId = $request->header('MCP-Session-Id');

        if (! is_string($sessionId) || trim($sessionId) === '' || $request->input('method') === 'initialize') {
            return null;
        }

        $session = Cache::get('mcp-session:'.$sessionId);
        $connection = $request->attributes->get('mcp_connection');
        $matchesConnection = is_array($session)
            && $connection instanceof McpConnection
            && ($session['connection_public_id'] ?? null) === $connection->public_id
            && ($session['org_id'] ?? null) === $claims['org_id'];

        if ($matchesConnection) {
            return null;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $request->input('id'),
            'error' => [
                'code' => -32001,
                'message' => 'MCP session is invalid or expired. Initialize a new session and retry.',
                'data' => [
                    'artfct' => [
                        'errorCode' => 'session_expired',
                        'retryable' => false,
                        'nextAction' => 'initialize',
                    ],
                ],
            ],
            // A step-up authorization can replace the connection. The MCP
            // streamable HTTP spec has clients reinitialize when their
            // previous session returns 404, so every MCP endpoint answers 404.
        ], 404);
    }

    /**
     * Keep hosted MCP clients visible and revocable in the same connection
     * registry used by the local CLI. The credential JTI is the stable key;
     * client-provided metadata is display-only. Agent tokens prefer the
     * token name as the connection label so bots show up as "Hoku".
     *
     * @param  array{jti: string, user_id: string, role: string, scope?: string}  $claims
     */
    private function syncHostedConnection(Request $request, array $claims, Team $team, AuditLogger $auditLogger, ?OrgToken $orgToken = null): void
    {
        $params = $request->json('params', []);
        $clientInfo = is_array($params) && is_array($params['clientInfo'] ?? null)
            ? $params['clientInfo']
            : [];
        $agentName = $orgToken?->isAgent() === true ? $this->boundedString($orgToken->name, 100) : null;
        $clientName = $this->boundedString(
            $clientInfo['name'] ?? $request->header('MCP-Client-Name') ?? $agentName,
            100,
        );
        $clientVersion = $this->boundedString($clientInfo['version'] ?? $request->header('MCP-Client-Version'), 50);
        $connection = $this->resolveHostedConnection($claims, $orgToken);
        $isNew = $connection === null;

        if ($isNew) {
            $clientName ??= $agentName ?? $this->boundedString($request->userAgent(), 100) ?? 'unknown-mcp-client';
        }

        if ($isNew) {
            $connection = new McpConnection;
            $connection->forceFill([
                'public_id' => (string) Str::uuid(),
                'credential_jti' => $claims['jti'],
                'team_id' => $team->id,
                'user_id' => User::query()->whereKey((int) $claims['user_id'])->value('id'),
                'name' => $agentName ?? ($clientName.' MCP'),
            ]);
        }

        $connection->forceFill(array_filter([
            'client_name' => $clientName,
            'client_version' => $clientVersion,
            'protocol_version' => $this->protocolVersion($params) ?? $connection->protocol_version,
            'transport' => 'streamable-http',
            'scopes' => preg_split('/\s+/', trim((string) ($claims['scope'] ?? ''))) ?: [],
            'last_used_at' => now(),
        ], static fn (mixed $value, string $key): bool => $key === 'client_name' || $key === 'client_version' ? $value !== null : true, ARRAY_FILTER_USE_BOTH))->saveQuietly();
        $request->attributes->set('mcp_connection', $connection);
        $request->attributes->set('mcp_protocol_version', $connection->protocol_version);

        if ($isNew) {
            $auditLogger->recordForRequest(
                $request,
                AuditEventType::McpConnectionCreated,
                $team,
                (string) $claims['user_id'],
                "mcp_connection:{$connection->public_id}",
            );
        }

        if ($orgToken !== null && $orgToken->mcp_connection_id === null) {
            $orgToken->forceFill(['mcp_connection_id' => $connection->id])->saveQuietly();
        }
    }

    /**
     * Resolve the hosted MCP connection by the token's stable `mcp_connection_id`
     * first so in-flight requests carrying the previous unexpired JWT right after
     * an OAuth refresh still attach to the same connection instead of spawning a
     * duplicate row and triggering 404 session_expired.
     *
     * @param  array{jti: string}  $claims
     */
    private function resolveHostedConnection(array $claims, ?OrgToken $orgToken): ?McpConnection
    {
        if ($orgToken !== null && $orgToken->mcp_connection_id !== null) {
            $connection = McpConnection::query()->find($orgToken->mcp_connection_id);
            if ($connection instanceof McpConnection) {
                return $connection;
            }
        }

        return McpConnection::query()
            ->where('credential_jti', $claims['jti'])
            ->first();
    }

    private function boundedString(mixed $value, int $length): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $length);
    }

    private function protocolVersion(mixed $params): ?string
    {
        return is_array($params)
            ? $this->boundedString($params['protocolVersion'] ?? null, 32)
            : null;
    }
}
