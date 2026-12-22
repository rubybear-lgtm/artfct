<?php

namespace App\Mcp\Support;

use App\Models\McpConnection;

/**
 * The provenance recorded with a version an MCP tool publishes: which agent,
 * model, session and tool made it, and where each value came from.
 */
final class PublishProvenance
{
    /** @return array<string, mixed> */
    public static function for(string $tool, ?string $model): array
    {
        $rawSessionId = request()->header('MCP-Session-Id');
        $sessionId = is_string($rawSessionId) && trim($rawSessionId) !== '' ? trim($rawSessionId) : null;
        [$agent, $agentVersion, $agentSource] = self::publishingAgent();

        return [
            'agent' => $agent,
            'agent_raw' => $agent,
            'agent_version' => $agentVersion,
            'model' => $model,
            'session_id' => $sessionId,
            'tool' => $tool,
            'repo_url' => null,
            'branch' => null,
            'commit_sha' => null,
            'dirty' => null,
            'source_path' => null,
            'client' => 'artfct-remote-mcp',
            'client_version' => '1.0.0',
            'sources' => [
                'agent' => $agentSource,
                'agent_raw' => $agentSource,
                'agent_version' => $agentVersion === null ? 'absent' : $agentSource,
                'model' => $model === null ? 'absent' : 'self_reported',
                'session_id' => $sessionId === null ? 'absent' : 'process',
                'tool' => 'config',
                'repo_url' => 'absent',
                'branch' => 'absent',
                'commit_sha' => 'absent',
                'dirty' => 'absent',
                'source_path' => 'absent',
            ],
        ];
    }

    /**
     * The agent recorded as the publisher. An agent token's name is set by a
     * workspace admin and authenticated, so it wins; the self-reported MCP
     * client identity is only the fallback when the credential names no agent.
     *
     * @return array{0: ?string, 1: ?string, 2: string} agent, version, provenance source
     */
    private static function publishingAgent(): array
    {
        $credentialName = McpContext::agentName();

        if ($credentialName !== null) {
            return [$credentialName, null, 'credential'];
        }

        return self::clientAgent();
    }

    /**
     * Prefer the hosted connection registry (filled from initialize clientInfo),
     * then the per-request MCP client headers.
     *
     * @return array{0: ?string, 1: ?string, 2: string} agent, version, provenance source
     */
    private static function clientAgent(): array
    {
        $http = McpContext::httpRequest();
        $connection = $http->attributes->get('mcp_connection');

        if ($connection instanceof McpConnection) {
            $name = filled($connection->client_name) ? (string) $connection->client_name : null;
            $version = filled($connection->client_version) ? (string) $connection->client_version : null;

            if ($name !== null) {
                return [$name, $version, 'client_info'];
            }
        }

        $headerName = $http->header('MCP-Client-Name');
        $headerVersion = $http->header('MCP-Client-Version');
        $name = is_string($headerName) && trim($headerName) !== '' ? trim($headerName) : null;
        $version = is_string($headerVersion) && trim($headerVersion) !== '' ? trim($headerVersion) : null;

        if ($name !== null) {
            return [$name, $version, 'client_info'];
        }

        return [null, null, 'absent'];
    }
}
