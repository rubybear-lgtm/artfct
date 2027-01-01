<?php

namespace App\Mcp\Methods;

use App\Mcp\Support\McpContext;
use App\Models\McpConnection;
use App\Models\Team;
use App\Services\Reviews\ReviewService;
use Generator;
use Laravel\Mcp\Server\Methods\CallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * `tools/call` for every Artfct tool. Adds a text notice to a successful
 * response when the calling connection holds a seat with a stale verdict. The
 * structured result is left as it is, and error responses get no notice.
 */
final class ReviewNoticeCallTool extends CallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        return self::withNotices(parent::handle($request, $context), $request);
    }

    /**
     * Shared by the default and the ChatGPT `tools/call`, so the notice is
     * added in one place for both.
     *
     * @param  Generator<JsonRpcResponse>|JsonRpcResponse  $response
     * @return Generator<JsonRpcResponse>|JsonRpcResponse
     */
    public static function withNotices(Generator|JsonRpcResponse $response, JsonRpcRequest $request): Generator|JsonRpcResponse
    {
        if (! $response instanceof JsonRpcResponse) {
            return $response;
        }

        // Read from the request, not McpContext: a call with no workspace, such
        // as the ChatGPT sign-in tool, has no team and must pass through.
        $attributes = McpContext::httpRequest()->attributes;
        $connection = $attributes->get('mcp_connection');
        $team = $attributes->get('org_jwt_team');

        if (! $connection instanceof McpConnection || ! $team instanceof Team) {
            return $response;
        }

        $user = $connection->user;
        $notices = $user === null ? [] : app(ReviewService::class)->staleNotices($team, "conn:{$connection->id}", $user);
        $result = $response->toArray()['result'] ?? null;

        if ($notices === [] || ! is_array($result) || ($result['isError'] ?? false) === true) {
            return $response;
        }

        foreach ($notices as $notice) {
            $result['content'][] = [
                'type' => 'text',
                'text' => "Your verdict is stale. Your seat \"{$notice['seat']}\" on review {$notice['review_id']} reviewed v{$notice['verdict_version']}, and the page is now v{$notice['current_version']}. Read the new version, then call review_submit for review {$notice['review_id']} with that seat, version {$notice['current_version']}, and a new idempotency_key.",
            ];
        }

        return JsonRpcResponse::result($request->id, $result);
    }
}
