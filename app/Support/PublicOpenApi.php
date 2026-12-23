<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Public OpenAPI document: the on-disk contract with internal and
 * unimplemented operations removed so agents do not call them.
 */
final class PublicOpenApi
{
    /**
     * @return array<string, mixed>
     */
    public static function document(?string $serverUrl = null): array
    {
        /** @var array<string, mixed> $contract */
        $contract = json_decode(
            File::get(base_path('openapi/artfct.yaml')),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        $contract['servers'] = [[
            'url' => $serverUrl ?? (string) config('app.url'),
        ]];

        $paths = [];

        foreach ($contract['paths'] as $path => $item) {
            if (str_contains($path, '/internal') || ($item['x-internal'] ?? false) === true) {
                continue;
            }

            if (($item['x-status'] ?? null) === 'unimplemented') {
                continue;
            }

            $operations = [];

            foreach (['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'] as $method) {
                if (! isset($item[$method])) {
                    continue;
                }

                $operation = $item[$method];

                if (($operation['x-internal'] ?? false) === true) {
                    continue;
                }

                if (($operation['x-status'] ?? null) === 'unimplemented') {
                    continue;
                }

                $operations[$method] = $operation;
            }

            if ($operations === []) {
                continue;
            }

            $paths[$path] = [
                ...array_diff_key($item, array_flip(['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'])),
                ...$operations,
            ];
        }

        $contract['paths'] = $paths;

        return $contract;
    }

    /**
     * One-line summaries for llms-full.txt (public operations only).
     *
     * @return list<string>
     */
    public static function restApiSummaryLines(?string $baseUrl = null): array
    {
        $base = $baseUrl ?? (string) config('app.url');
        $contract = self::document($base);

        $lines = [
            '## REST API',
            '',
            "For your own code. Base URL {$base}. OpenAPI: {$base}/openapi.json. Send an organization API token, created in team settings under Agent & API tokens, as a bearer token. AI tools usually sign in with the browser; bots that only accept a header use an agent token on the same page (see {$base}/docs#connect-agent-token). Full reference: {$base}/docs#rest-api. Internal Worker routes and unimplemented endpoints are omitted from this public list.",
            '',
        ];

        foreach ($contract['paths'] as $path => $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                if (! isset($item[$method])) {
                    continue;
                }

                $summary = $item[$method]['summary'] ?? '';
                $lines[] = '- `'.strtoupper($method)." {$path}`".($summary !== '' ? ": {$summary}" : '');
            }
        }

        return $lines;
    }
}
