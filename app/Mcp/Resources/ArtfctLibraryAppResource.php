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

#[Uri('ui://artfct/library.html')]
#[Name('artfct-library-app')]
#[Title('Artfct Library')]
#[Description('Interactive searchable browser for your team\'s Artfct library and recent artifacts.')]
#[AppMeta(prefersBorder: false)]
final class ArtfctLibraryAppResource extends AppResource
{
    public function handle(): Response
    {
        return Response::text(view('mcp.apps.library')->render());
    }
}
