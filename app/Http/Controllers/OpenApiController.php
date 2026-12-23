<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\PublicOpenApi;
use Illuminate\Http\JsonResponse;

/**
 * Serves the public OpenAPI document at a stable URL for agents and tooling.
 */
class OpenApiController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()
            ->json(PublicOpenApi::document())
            ->header('Content-Type', 'application/json; charset=UTF-8');
    }
}
