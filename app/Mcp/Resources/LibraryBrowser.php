<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;

#[Uri('ui://artfct/library')]
#[Description('Search the connected workspace’s Artfct library.')]
final class LibraryBrowser extends AppResource
{
    public function handle(): Response
    {
        return Response::view('mcp.library-browser');
    }
}
