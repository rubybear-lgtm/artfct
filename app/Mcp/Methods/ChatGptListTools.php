<?php

namespace App\Mcp\Methods;

use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use Laravel\Mcp\Server\Transport\JsonRpcResponse;

final class ChatGptListTools extends ListTools
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $result = parent::handle($request, $context)->toArray()['result'];

        foreach ($result['tools'] as &$tool) {
            $tool['_meta']['securitySchemes'] ??= [
                [
                    'type' => 'oauth2',
                    'scopes' => $tool['_meta']['artfct']['requiredScopes'] ?? [],
                ],
            ];
        }

        return JsonRpcResponse::result($request->id, $result);
    }
}
