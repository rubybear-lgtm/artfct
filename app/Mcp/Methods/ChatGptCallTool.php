<?php

namespace App\Mcp\Methods;

use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpScopeRequired;
use Generator;
use Laravel\Mcp\Exceptions\JsonRpcException;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;
use Symfony\Component\HttpFoundation\HeaderBag;
use Throwable;

final class ChatGptCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $request->validate([
            'name' => ['nullable', 'string'],
        ]);

        if (is_null($request->get('name'))) {
            throw new JsonRpcException(
                'Missing [name] parameter.',
                -32602,
                $request->id,
            );
        }

        $tool = $context
            ->tools()
            ->first(
                fn ($tool): bool => $tool->name() === $request->params['name'],
                fn (): never => throw new JsonRpcException(
                    "Tool [{$request->params['name']}] not found.",
                    -32602,
                    $request->id,
                ),
            );

        if ($context->headers instanceof HeaderBag) {
            $this->validateMirroredHeaders($tool, $request, $context->headers);
        }

        $invoker = new class extends ToolInvoker
        {
            protected function toErrorResponse(Throwable $e): Response
            {
                if ($e instanceof McpScopeRequired) {
                    throw $e;
                }

                return parent::toErrorResponse($e);
            }
        };

        try {
            /** @throws McpScopeRequired The tool handler is invoked through the container. */
            return ReviewNoticeCallTool::withNotices($invoker->invoke($tool, $request), $request);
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
