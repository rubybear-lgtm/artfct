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
        $contract['components'] = self::usedComponents($contract);
        $contract['tags'] = self::usedTags($contract);

        return $contract;
    }

    /**
     * @param  array<string, mixed>  $contract
     * @return array<string, mixed>
     */
    private static function usedComponents(array $contract): array
    {
        $components = $contract['components'] ?? [];
        $needed = [];
        self::collectComponentRefs($contract['paths'] ?? [], $needed);

        $changed = true;
        while ($changed) {
            $changed = false;
            foreach (array_keys($needed) as $ref) {
                $parts = explode('/', ltrim($ref, '#/'));
                if ($parts[0] !== 'components' || ! isset($parts[1], $parts[2])) {
                    continue;
                }

                $before = count($needed);
                self::collectComponentRefs($components[$parts[1]][$parts[2]] ?? null, $needed);
                if (count($needed) !== $before) {
                    $changed = true;
                }
            }
        }

        $kept = [];
        foreach ($components as $section => $entries) {
            if ($section === 'securitySchemes' || ! is_array($entries)) {
                $kept[$section] = $entries;

                continue;
            }

            foreach ($entries as $name => $definition) {
                if (isset($needed['#/components/'.$section.'/'.$name])) {
                    $kept[$section][$name] = $definition;
                }
            }
        }

        return $kept;
    }

    /**
     * @param  array<string, mixed>  $contract
     * @return list<array<string, mixed>>
     */
    private static function usedTags(array $contract): array
    {
        $used = [];

        foreach ($contract['paths'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            foreach (['get', 'post', 'put', 'patch', 'delete', 'options', 'head', 'trace'] as $method) {
                foreach ($item[$method]['tags'] ?? [] as $tag) {
                    $used[$tag] = true;
                }
            }
        }

        return array_values(array_filter(
            $contract['tags'] ?? [],
            fn (mixed $tag): bool => is_array($tag) && isset($used[$tag['name'] ?? '']),
        ));
    }

    /**
     * @param  array<string, true>  $needed
     */
    private static function collectComponentRefs(mixed $node, array &$needed): void
    {
        if (! is_array($node)) {
            return;
        }

        if (isset($node['$ref']) && is_string($node['$ref']) && str_starts_with($node['$ref'], '#/components/')) {
            $needed[$node['$ref']] = true;
        }

        foreach ($node as $child) {
            self::collectComponentRefs($child, $needed);
        }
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
