<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;
use Laravel\Mcp\Server\Ui\Enums\Permission;
use Laravel\Mcp\Server\Ui\Permissions;

#[Uri('ui://artfct/review-card')]
#[Description('Seats, verdicts and invites for an Artfct review, refreshed while on screen.')]
final class ReviewCard extends AppResource
{
    public function appMeta(): AppMeta
    {
        $origin = rtrim((string) config('app.url'), '/');

        return AppMeta::make()
            ->csp(Csp::make()->resourceDomains([$origin]))
            ->permissions(Permissions::make()->allow(Permission::ClipboardWrite))
            ->domain($origin);
    }

    public function handle(): Response
    {
        return Response::view('mcp.review-card');
    }
}
