<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\McpErrorResponse;
use App\Mcp\Support\McpTelemetry;
use App\Services\Reviews\ReviewException;
use Closure;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/** Shared plumbing for the `review_*` tools. The rules live in ReviewService. */
abstract class ReviewTool extends Tool
{
    /**
     * @param  Closure(): (array<string, mixed>|ResponseFactory)  $work
     */
    protected function respond(string $tool, int $startedAt, Closure $work): ResponseFactory
    {
        try {
            $result = $work();
        } catch (ReviewException $exception) {
            app(McpTelemetry::class)->record($tool, $exception->errorCode, $startedAt);

            return McpErrorResponse::error($exception->getMessage(), $exception->errorCode, false, null, $exception->details);
        }

        if ($result instanceof ResponseFactory) {
            return $result;
        }

        app(McpTelemetry::class)->record($tool, 'success', $startedAt, $result['artifact_id']);

        return Response::structured($result);
    }
}
