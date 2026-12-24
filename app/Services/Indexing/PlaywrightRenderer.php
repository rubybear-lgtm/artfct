<?php

namespace App\Services\Indexing;

use App\Services\Artifacts\ArtifactAccessLink;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Renders an artifact in the Chromium sidecar (`scripts/renderer`), which has no
 * route out of its network. The sidecar opens the artifact's own signed link and
 * answers every request for that origin from the engine.
 */
final class PlaywrightRenderer implements RendererContract
{
    private const RENDER_TIMEOUT_MS = 15000;

    public function render(string $orgId, string $artifactId, string $html): RenderResult
    {
        $endpoint = rtrim((string) config('indexing.renderer.url'), '/');
        if ($endpoint === '') {
            throw new RuntimeException('The renderer is not configured.');
        }

        // Indexing renders private artifacts too, so it mints as the
        // server-side `system` viewer with the private-seeing scope.
        $url = ArtifactAccessLink::default()->forArtifact($orgId, $artifactId, viewer: 'system', viewerSeesPrivate: true);
        if ($url === null) {
            throw new RuntimeException('Artifact access signing must be configured to render artifacts.');
        }

        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(20)
                ->post($endpoint.'/render', ['url' => $url, 'timeout_ms' => self::RENDER_TIMEOUT_MS]);
        } catch (ConnectionException) {
            // The exception message can contain the signed link.
            throw new RenderTimeoutException('The renderer timed out or could not connect.');
        }

        if (in_array($response->status(), [408, 503, 504], true)) {
            throw new RenderTimeoutException('The renderer exceeded its render timeout.');
        }
        if (! $response->successful()) {
            throw new RuntimeException('The renderer request failed (HTTP '.$response->status().').');
        }

        $text = $response->json('text');
        $title = $response->json('title');
        $headings = $response->json('headings');
        if (! is_string($text) || ! is_array($headings) || ! array_all($headings, fn (mixed $heading): bool => is_string($heading))) {
            throw new RuntimeException('The renderer returned malformed extraction data.');
        }

        return new RenderResult(trim($text), is_string($title) && $title !== '' ? $title : null, array_values($headings));
    }
}
