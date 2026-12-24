<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\SitemapUrls;
use Illuminate\Http\Response;

/**
 * The sitemap reads the same post list the index does, so a published draft
 * cannot be missing from one of them.
 */
class SitemapController extends Controller
{
    public function __construct(private readonly SitemapUrls $sitemapUrls) {}

    public function __invoke(): Response
    {
        $xml = view('sitemap', ['urls' => $this->sitemapUrls->entries()])->render();

        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".$xml)
            ->header('Content-Type', 'text/xml');
    }
}
