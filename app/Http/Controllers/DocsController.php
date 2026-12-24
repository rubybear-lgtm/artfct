<?php

namespace App\Http\Controllers;

use App\Support\AiToolSetup;
use App\Support\PublicOpenApi;
use App\Support\PublicPricing;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renders the API reference from the OpenAPI contract. A controller rather
 * than a `Route::inertia()` closure prop, because closures in route props
 * cannot be serialized by `route:cache` (run by the deploy build).
 */
class DocsController extends Controller
{
    public function __invoke(): Response
    {
        return Inertia::render('docs', [
            'meta' => [
                'title' => 'Documentation — Artfct',
                'description' => 'Connect Claude, ChatGPT, Cursor, Codex and other AI tools to Artfct in about a minute, then use skills and the REST API.',
            ],
            'setup' => fn (): array => AiToolSetup::forCurrentEnvironment()->toArray(),
            'freePlanLimits' => PublicPricing::freePlanSentence(),
            'openapiUrl' => url('/openapi.json'),
            'contract' => fn (): array => PublicOpenApi::document(rtrim((string) config('app.url'), '/')),
        ]);
    }
}
