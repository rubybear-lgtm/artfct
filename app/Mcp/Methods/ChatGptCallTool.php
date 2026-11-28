<?php

namespace App\Mcp\Methods;

use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpScopeRequired;
use Generator;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use Laravel\Mcp\Server\Transport\JsonRpcResponse;

final class ChatGptCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        try {
            /** @throws McpScopeRequired The tool handler is invoked through the container. */
            return parent::handle($request, $context);
        } catch (McpScopeRequired $exception) {
            $granted = preg_split('/\s+/', trim(McpContext::claims()['scope'] ?? ''), flags: PREG_SPLIT_NO_EMPTY) ?: [];
            $scopes = implode(' ', [...$granted, $exception->scope]);
            $metadata = route('mcp.oauth.protected-resource.nested', ['path' => 'mcp/chatgpt']);

            return JsonRpcResponse::result($request->id, [
                'content' => [['type' => 'text', 'text' => $exception->getMessage()]],
                'isError' => true,
                '_meta' => [
                    'mcp/www_authenticate' => [
                        'Bearer resource_metadata="'.$metadata.'", scope="'.$scopes
                            .'", error="insufficient_scope", error_description="Grant the required permission to continue"',
                    ],
                ],
            ]);
        }
    }
}
