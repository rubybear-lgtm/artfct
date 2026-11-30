<?php

namespace App\Mcp\Methods;

use Laravel\Mcp\Server\Methods\ListTools;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Transport\JsonRpcRequest;
use Laravel\Mcp\Server\Transport\JsonRpcResponse;

/**
 * Directory validators read a tool's display name from `annotations.title`.
 * The framework only emits the top-level `title`, so this copies it into the
 * annotations of every listed tool and keeps the top-level one.
 */
class ListToolsWithAnnotationTitles extends ListTools
{
    public function handle(JsonRpcRequest $request, ServerContext $context): JsonRpcResponse
    {
        $result = $this->withAnnotationTitles(parent::handle($request, $context)->toArray()['result']);

        return JsonRpcResponse::result($request->id, $result);
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    protected function withAnnotationTitles(array $result): array
    {
        foreach ($result['tools'] ?? [] as $index => $tool) {
            if (! isset($tool['title']) || ! is_string($tool['title'])) {
                continue;
            }

            $annotations = (array) ($tool['annotations'] ?? []);
            $annotations['title'] ??= $tool['title'];
            $result['tools'][$index]['annotations'] = $annotations;
        }

        return $result;
    }
}
