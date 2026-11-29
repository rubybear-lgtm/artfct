<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Ui\AppMeta;
use Laravel\Mcp\Server\Ui\Csp;

#[Uri('ui://artfct/library')]
#[Description('Search the connected workspace’s Artfct library.')]
final class LibraryBrowser extends AppResource
{
    public function appMeta(): AppMeta
    {
        return AppMeta::make()
            ->csp(Csp::make()->resourceDomains(['https://fonts.bunny.net']))
            ->domain(rtrim((string) config('app.url'), '/'));
    }

    public function handle(): Response
    {
        return Response::view('mcp.library-browser');
    }
}
