<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;

#[Uri('ui://artfct/artifact-card')]
#[Description('Version, description and link for the selected Artfct artifact.')]
final class ArtifactCard extends AppResource
{
    public function appMeta(): AppMeta
    {
        $origin = rtrim((string) config('app.url'), '/');

        return AppMeta::make()
            ->csp(Csp::make()->resourceDomains([$origin]))
            ->domain($origin);
    }

    public function handle(): Response
    {
        return Response::view('mcp.artifact-card');
    }
}
