<!DOCTYPE html>
<html
    lang="{{ str_replace('_', '-', app()->getLocale()) }}"
    @class([
        'app-theme' => ! in_array($page['component'] ?? null, ['landing'], true),
        'dark' => ($appearance ?? 'system') == 'dark',
        'landing-page' => ($page['component'] ?? null) === 'landing',
    ])
>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <script>
            (function () {
                try {
                    var t = localStorage.getItem('artfct-theme');
                    if (t === 'dark' || t === 'light') {
                        document.documentElement.setAttribute('data-theme', t);
                    }
                } catch (e) {}
            })();
        </script>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @if (($page['component'] ?? null) === 'landing')
            <link rel="alternate" type="text/markdown" href="{{ route('home') }}">
            <link rel="alternate" type="text/plain" title="Artfct for AI tools" href="{{ route('llms.index') }}">
        @endif

        {{-- OG / social meta --}}
        <meta property="og:site_name" content="Artfct" />
        <meta property="og:image" content="{{ asset('og-image.png') }}" />
        <meta property="og:image:width" content="1200" />
        <meta property="og:image:height" content="630" />
        <meta name="twitter:card" content="summary_large_image" />
        <meta name="twitter:image" content="{{ asset('og-image.png') }}" />

        @php
            $canonicalUrl = request()->path() === '/' ? rtrim(url('/'), '/').'/' : url()->current();
            $homeUrl = rtrim(url('/'), '/').'/';
            $meta = $page['props']['meta'] ?? [];
            $pageTitle = $meta['title'] ?? 'artfct';
            $pageDescription = $meta['description'] ?? 'Artfct indexes the reports, specs, tables and mockups your agents make, so Claude, Cursor, Codex and ChatGPT can search, read and cite each other’s work.';
            $component = $page['component'] ?? null;
            $blogPost = $component === 'blog-show' ? ($page['props']['post'] ?? null) : null;
            $faqItems = array_values(is_array($page['props']['faqs'] ?? null)
                ? $page['props']['faqs']
                : ($component === 'landing' && is_array($page['props']['answers'] ?? null) ? $page['props']['answers'] : []));
            $connectGuide = $component === 'connect-show' ? ($page['props']['guide'] ?? null) : null;

            $breadcrumbs = match ($component) {
                'docs' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Documentation', 'item' => url('/docs')],
                ],
                'connect-index' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Connect', 'item' => route('connect.index')],
                ],
                'connect-show' => $connectGuide ? [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Connect', 'item' => route('connect.index')],
                    ['name' => $connectGuide['label'], 'item' => $canonicalUrl],
                ] : [],
                'blog' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Blog', 'item' => route('blog')],
                ],
                'blog-show' => $blogPost ? [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Blog', 'item' => route('blog')],
                    ['name' => $blogPost['title'], 'item' => $canonicalUrl],
                ] : [],
                'legal/terms' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Terms', 'item' => route('terms')],
                ],
                'legal/privacy' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Privacy', 'item' => route('privacy')],
                ],
                'legal/support' => [
                    ['name' => 'Home', 'item' => $homeUrl],
                    ['name' => 'Support', 'item' => route('support')],
                ],
                default => [],
            };
        @endphp

        {{-- canonical --}}
        <link rel="canonical" href="{{ $canonicalUrl }}" />

        <x-inertia::head>
            <title>{{ $pageTitle }}</title>
            <meta name="description" content="{{ $pageDescription }}" />
            <meta property="og:title" content="{{ $pageTitle }}" />
            <meta property="og:description" content="{{ $pageDescription }}" />
            <meta name="twitter:title" content="{{ $pageTitle }}" />
            <meta name="twitter:description" content="{{ $pageDescription }}" />
        </x-inertia::head>
        <meta property="og:url" content="{{ $canonicalUrl }}" />
        <meta property="og:type" content="{{ $blogPost ? 'article' : 'website' }}" />

        {{-- structured data --}}
        @php
            $jsonFlags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG;
            $siteJson = json_encode([
                '@context' => 'https://schema.org',
                '@graph' => [
                    ...(($page['component'] ?? null) === 'landing' ? [[
                        '@type' => 'WebPage',
                        '@id' => 'https://artfct.dev/#homepage',
                        'url' => 'https://artfct.dev/',
                        'name' => $pageTitle,
                        'description' => $pageDescription,
                        'mainEntity' => ['@id' => 'https://artfct.dev/#app'],
                    ]] : []),
                    [
                        '@type' => 'WebApplication',
                        '@id' => 'https://artfct.dev/#app',
                        'publisher' => ['@id' => 'https://artfct.dev/#organization'],
                        'name' => 'Artfct',
                        'alternateName' => 'Artfct AI artifacts',
                        'url' => 'https://artfct.dev',
                        'description' => \App\Support\LandingAnswers::DESCRIPTION,
                        'applicationCategory' => 'BusinessApplication',
                        'operatingSystem' => 'Web',
                    ],
                    [
                        '@type' => 'SoftwareApplication',
                        'publisher' => ['@id' => 'https://artfct.dev/#organization'],
                        'name' => 'Artfct',
                        'alternateName' => 'Artfct AI artifacts',
                        'url' => 'https://artfct.dev',
                        'description' => \App\Support\LandingAnswers::DESCRIPTION,
                        'applicationCategory' => 'DeveloperApplication',
                        'operatingSystem' => 'Web',
                        'offers' => [
                            '@type' => 'Offer',
                            'price' => '0',
                            'priceCurrency' => 'USD',
                        ],
                    ],
                    [
                        '@type' => 'Organization',
                        '@id' => 'https://artfct.dev/#organization',
                        'name' => 'Artfct',
                        'url' => 'https://artfct.dev',
                        'logo' => asset('apple-touch-icon.png'),
                    ],
                ],
            ], $jsonFlags);
        @endphp
        <script type="application/ld+json">{!! $siteJson !!}</script>

        @if ($blogPost)
            @php
                $blogPostingJson = json_encode(array_filter([
                    '@context' => 'https://schema.org',
                    '@type' => 'BlogPosting',
                    'headline' => $blogPost['title'],
                    'description' => $blogPost['description'],
                    'datePublished' => $blogPost['date'],
                    'dateModified' => $blogPost['updated'] ?? null,
                    'image' => asset('og-image.png'),
                    'mainEntityOfPage' => $canonicalUrl,
                    'author' => ['@type' => 'Organization', 'name' => 'Artfct', 'url' => 'https://artfct.dev'],
                    'publisher' => ['@type' => 'Organization', 'name' => 'Artfct', 'url' => 'https://artfct.dev'],
                ], fn ($value): bool => $value !== null), $jsonFlags);
            @endphp
            <script type="application/ld+json">{!! $blogPostingJson !!}</script>
        @endif

        @if ($faqItems !== [])
            @php
                $faqPageJson = json_encode([
                    '@context' => 'https://schema.org',
                    '@type' => 'FAQPage',
                    'mainEntity' => array_map(fn (array $item): array => [
                        '@type' => 'Question',
                        'name' => $item['question'],
                        'acceptedAnswer' => [
                            '@type' => 'Answer',
                            'text' => $item['answer'],
                        ],
                    ], $faqItems),
                ], $jsonFlags);
            @endphp
            <script type="application/ld+json">{!! $faqPageJson !!}</script>
        @endif

        @if ($breadcrumbs !== [])
            @php
                $breadcrumbJson = json_encode([
                    '@context' => 'https://schema.org',
                    '@type' => 'BreadcrumbList',
                    'itemListElement' => array_values(array_map(
                        fn (array $crumb, int $index): array => [
                            '@type' => 'ListItem',
                            'position' => $index + 1,
                            'name' => $crumb['name'],
                            'item' => $crumb['item'],
                        ],
                        $breadcrumbs,
                        array_keys($breadcrumbs),
                    )),
                ], $jsonFlags);
            @endphp
            <script type="application/ld+json">{!! $breadcrumbJson !!}</script>
        @endif

        @if (($page['component'] ?? null) === 'landing')
            <link rel="preload" as="image" href="/images/landing/hero-burst.jpg" media="(prefers-color-scheme: light)" fetchpriority="high">
            <link rel="preload" as="image" href="/images/backgrounds/dark/06-moor.jpg" media="(prefers-color-scheme: dark)" fetchpriority="high">
            {{ (clone app(\Illuminate\Foundation\Vite::class))->usePreloadTagAttributes(fn ($key) => $key === 'fonts' ? false : [])->fonts() }}
        @else
            @fonts
        @endif

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />

        {{-- Fallback content for crawlers that do not run JavaScript, printed only
             when the SSR render did not happen. With SSR the page itself is in
             the HTML, and a second copy would add a second H1 and hidden text
             that differs from what people see (RUB-489). --}}
        @php
            $serverRendered = app(\Inertia\Ssr\SsrState::class)->dispatch() !== null;
        @endphp
        @unless ($serverRendered)
        @if (($page['component'] ?? null) === 'landing')
            <noscript><style>
                #ssr-fallback {position:static!important;width:auto!important;height:auto!important;clip:auto!important;white-space:normal!important;max-width:48rem;margin:3rem auto!important;padding:1.5rem!important}
                #ssr-fallback :is(h1,h2,h3){font-family:Newsreader,serif;font-size:1.6em;margin-top:1em}
                #ssr-fallback a{display:inline-block;text-decoration:underline;margin:1em 1em 0 0}
            </style></noscript>
        @endif
        <div id="ssr-fallback" style="position:absolute;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border-width:0">
            @php
                $fallbackMeta = $page['props']['meta'] ?? [];
                $fallbackTitle = $fallbackMeta['title'] ?? 'artfct';
            @endphp

            @switch($page['component'] ?? '')
                @case('landing')
                    <h1>Every agent sees what the others made.</h1>
                    <p>Share a report, spec, table or mockup in Artfct. Your team’s AI tools can find it, read it and cite the source.</p>
                    <h2 id="questions">Questions about Artfct</h2>
                    @foreach ($page['props']['answers'] ?? [] as $item)
                        <h3>{{ $item['question'] }}</h3>
                        <p>{{ $item['answer'] }}</p>
                    @endforeach
                    <h2 id="plans">Pricing</h2>
                    <p>Artfct offers Free and Pro for individuals, Team for groups and Business for organizations.</p>
                    <h2>Connect your agent</h2>
                    <a href="{{ route('connect.index') }}">Setup guides</a>
                    <a href="{{ route('docs') }}">Documentation</a>
                    @foreach ($page['props']['connectGuides'] ?? [] as $guide)
                        <a href="{{ route('connect.show', $guide['id']) }}">{{ $guide['label'] }}</a>
                    @endforeach
                    @foreach ($page['props']['latestPosts'] ?? [] as $post)
                        <a href="{{ route('blog.show', $post['slug']) }}">{{ $post['title'] }}</a>
                    @endforeach
                    @break

                @case('docs')
                    <h1>{{ $fallbackTitle }}</h1>
                    <p>{{ $pageDescription }}</p>
                    <p>Full REST API reference for creating, serving, listing, and managing HTML artifacts programmatically. Includes setup guides for connecting your AI tool and installing the artfct skill.</p>
                    @break

                @case('blog')
                    <h1>{{ $fallbackTitle }}</h1>
                    <p>{{ $pageDescription }}</p>
                    @break

                {{-- An article's title and description. The body is React blocks and
                     is not server-rendered into this crawler fallback. --}}
                @case('blog-show')
                    <h1>{{ $fallbackTitle }}</h1>
                    <p>{{ $pageDescription }}</p>
                    @break

                @default
                    <h1>{{ $fallbackTitle }}</h1>
            @endswitch
        </div>

        <script>
            (function () {
                var fallback = document.getElementById('ssr-fallback');
                if (!fallback) return;
                var check = function () {
                    var app = document.getElementById('app');
                    if (app && app.children.length > 0) {
                        fallback.remove();
                    } else {
                        requestAnimationFrame(check);
                    }
                };
                requestAnimationFrame(check);
            })();
        </script>
        @endunless
    </body>
</html>
