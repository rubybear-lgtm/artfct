<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;

#[Uri('ui://artfct/preview.html')]
#[Name('artfct-preview-app')]
#[Title('Artfct Artifact Preview')]
#[Description('Interactive artifact preview card showing title, sharing, version, share link, and comments.')]
#[AppMeta(prefersBorder: true)]
final class ArtifactPreviewAppResource extends AppResource
{
    public function handle(): Response
    {
        return Response::text(view('mcp.apps.preview')->render());
    }
}
