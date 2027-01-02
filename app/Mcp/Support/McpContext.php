<?php

namespace App\Mcp\Support;

use App\Models\McpConnection;
use App\Models\OrgToken;
use App\Models\Team;
use App\Services\Reviews\ReviewActor;
use App\Support\ClientIp;
use App\Support\SelfHosted;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request as HttpRequest;

final class McpContext
{
    public static function team(): Team
    {
        /** @var Team|null $team */
        $team = request()->attributes->get('org_jwt_team');

        if (! $team instanceof Team) {
            throw new AuthorizationException('The MCP connection is not associated with a workspace.');
        }

        return $team;
    }

    /** @return array{jti: string, user_id: string, role: string, scope?: string} */
    public static function claims(): array
    {
        /** @var array{jti: string, user_id: string, role: string, scope?: string}|null $claims */
        $claims = request()->attributes->get('org_jwt_claims');

        if (! is_array($claims)) {
            throw new AuthorizationException('The MCP connection is not authenticated.');
        }

        return $claims;
    }

    public static function requireScope(string $scope, ?string $tool = null): void
    {
        $claims = self::claims();
        $scopes = preg_split('/\s+/', trim((string) ($claims['scope'] ?? '')));

        if (! in_array($scope, $scopes ?: [], true)) {
            if ($tool !== null) {
                app(McpTelemetry::class)->record($tool, 'denied', hrtime(true));
            }

            if (self::httpRequest()->is('mcp/chatgpt')) {
                throw new McpScopeRequired($scope);
            }

            throw new AuthorizationException(
                "insufficient_scope: The MCP connection requires the {$scope} scope.",
            );
        }
    }

    public static function actor(): string
    {
        return self::claims()['user_id'];
    }

    /** The identity a review seat is held by: the connection, else the person. */
    public static function reviewActor(): ReviewActor
    {
        $connection = self::httpRequest()->attributes->get('mcp_connection');
        $connection = $connection instanceof McpConnection ? $connection : null;

        return new ReviewActor(
            (int) self::actor(),
            $connection !== null ? "conn:{$connection->id}" : 'user:'.self::actor(),
            $connection?->client_name,
        );
    }

    /**
     * The org token that authenticated this request, when the bearer maps to
     * a stored row (agent tokens and Settings → Tokens API credentials).
     */
    public static function orgToken(): ?OrgToken
    {
        $token = self::httpRequest()->attributes->get('org_token');

        return $token instanceof OrgToken ? $token : null;
    }

    /**
     * Display name for an agent token (e.g. "Hoku"), or null for OAuth /
     * unscoped API credentials that are not agent tokens.
     */
    public static function agentName(): ?string
    {
        $name = self::httpRequest()->attributes->get('agent_token_name');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function httpRequest(): HttpRequest
    {
        /** @var HttpRequest $request */
        $request = request();

        return $request;
    }

    /**
     * Self-hosted, the engine's audit trail names the agent's address and not
     * this server's. This appends the caller to the chain it sent, as any proxy
     * does. The engine decides which hops to believe (`ARTFCT_TRUSTED_PROXIES`).
     *
     * @return array<string, string>
     */
    public static function forwardedFor(): array
    {
        $request = self::httpRequest();

        if (! SelfHosted::isSelfHosted()) {
            return [];
        }

        return ['X-Forwarded-For' => implode(', ', array_filter([
            $request->header('X-Forwarded-For'),
            ClientIp::for($request),
        ]))];
    }
}
