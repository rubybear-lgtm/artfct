<?php

use App\Support\AiToolSetup;

test('the landing page hero stage plays the whole story', function () {
    visit('/')
        ->assertNoJavaScriptErrors()
        ->assertPresent('@landing-flow')
        ->assertScript('document.querySelectorAll(\'[data-testid="landing-flow"] img\').length', 4)
        ->assertScript('document.querySelectorAll(\'[data-testid="landing-flow"] .fs-win\').length', 1);
});

test('the hero names each tool and keeps the same report across handoffs', function () {
    $page = visit('/')->resize(1440, 800);
    $page->script('localStorage.clear(); location.reload()');
    $page->assertPresent('.pricing-caption');
    $page->script('window.initialReport = document.querySelector(".pricing-float")');

    foreach ([
        [1200, 'Claude', 'Marketing creates a pricing report.'],
        [3400, 'Artfct', 'They share it with the team.'],
        [7200, 'Cursor', 'Product uses it in a different AI tool.'],
    ] as [$time, $tool, $caption]) {
        $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = '.$time);
        $page->assertSeeIn('.pricing-caption', $caption)
            ->assertSeeIn('.pricing-header [data-active=true]', $tool)
            ->assertScript('window.initialReport === document.querySelector(".pricing-float")', true);
    }

    $page->assertSeeIn('.pricing-cite', 'Pricing teardown')->assertNoJavaScriptErrors();
});

test('each hero loop hands the report between two different AI tools', function () {
    $page = visit('/')->resize(1440, 800);
    $page->script('localStorage.clear(); location.reload()');
    $page->assertPresent('.pricing-caption');

    foreach ([
        [0, 1200, 'Claude', 'Cursor'],
        [1, 1200, 'ChatGPT', 'Claude'],
        [2, 1200, 'Grok', 'ChatGPT'],
        [3, 1200, 'Hermes Agent', 'Grok'],
        [4, 1200, 'Cursor', 'Hermes Agent'],
        [5, 1200, 'Claude', 'Cursor'],
    ] as [$loop, $at, $source, $receiver]) {
        $base = $loop * 11200;
        $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = '.($base + $at));
        $page->assertSeeIn('.pricing-header [data-active=true]', $source);
        $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = '.($base + 7200));
        $page->assertSeeIn('.pricing-header [data-active=true]', $receiver)
            ->assertSeeIn('.pricing-cite', 'Pricing teardown');
    }

    $page->assertNoJavaScriptErrors();
});

test('each refresh starts the hero on the next AI tool', function () {
    $page = visit('/')->resize(1440, 800);
    $page->script('localStorage.clear(); location.reload()');
    $page->assertPresent('.pricing-caption');
    $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = 7200');
    $page->assertSeeIn('.pricing-header [data-active=true]', 'Cursor');
    $page->script('location.reload()');
    $page->assertPresent('.pricing-caption');
    $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = 7200');
    $page->assertSeeIn('.pricing-header [data-active=true]', 'Claude')
        ->assertNoJavaScriptErrors();
});

test('the hero closes on the campaign line and returns to Claude', function () {
    $page = visit('/')->resize(1440, 800);
    $page->assertPresent('[aria-label="Pause Pricing demo"]');
    $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = 9900');
    $page->assertSeeIn('.hero-signoff', 'Your agent makes it, Artfct keeps it.');
    $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = 11300');
    $page->assertSeeIn('.pricing-caption', 'Marketing creates a pricing report.')
        ->assertMissing('.hero-signoff')
        ->assertNoJavaScriptErrors();
});

test('the landing_page root class follows client navigation', function () {
    $page = visit('/');

    $page->assertScript(
        'document.documentElement.classList.contains("landing-page")',
        true,
    );

    $page->navigate('/docs')
        ->assertScript(
            'document.documentElement.classList.contains("landing-page")',
            false,
        );

    $page->navigate('/')
        ->assertScript(
            'document.documentElement.classList.contains("landing-page")',
            true,
        )
        ->assertNoJavaScriptErrors();
});

test('the headline and the whole hero stage fit one laptop screen', function () {
    visit('/')
        ->resize(1440, 800)
        ->assertScript('document.querySelector(".strip .campaign-mark").getBoundingClientRect().bottom <= window.innerHeight + 1', true)
        ->assertScript('document.querySelector(\'[data-testid="landing-flow"]\').getBoundingClientRect().bottom <= window.innerHeight + 1', true)
        ->assertScript('document.querySelector(\'[data-testid="landing-hero-cta"]\').getBoundingClientRect().bottom <= window.innerHeight', true)
        ->assertNoJavaScriptErrors();
});

test('the four steps are separate sections under a sticky index', function () {
    visit('/')
        ->resize(1440, 800)
        ->assertScript('document.querySelectorAll(\'[data-testid^="landing-step-"]\').length', 4)
        ->assertScript('Array.from(document.querySelectorAll(\'[data-testid^="landing-step-"] h2\')).map((el) => el.textContent).join(",")', 'Ask,Share,Find,Use')
        ->assertScript('getComputedStyle(document.querySelector(".story-index")).position', 'sticky')
        ->assertScript('document.querySelectorAll(".story-index a").length', 4)
        ->assertScript('Array.from(document.querySelectorAll(\'[data-testid^="landing-step-"]\')).every((el) => getComputedStyle(el).position !== "sticky" && el.getBoundingClientRect().height >= window.innerHeight * 0.7)', true)
        ->assertNoJavaScriptErrors();
});

test('every window is finished before it plays', function () {
    visit('/')
        ->resize(1440, 800)
        ->assertScript('document.querySelector(\'[data-testid="landing-step-use"]\').textContent.includes("Source: Pricing teardown")', true)
        ->assertScript('document.querySelector(\'[data-testid="landing-step-ask"]\').textContent.includes("Pricing teardown")', true)
        ->assertNoJavaScriptErrors();
});

test('a step plays on arrival and shows its finished state', function () {
    $page = visit('/')->resize(1440, 800);

    $page->script('document.querySelector(\'[data-testid="landing-step-ask"]\').scrollIntoView()');
    $page->assertPresent('[aria-label="Pause Ask"]')->wait(5)
        ->assertSeeIn('@landing-step-ask', 'Pricing teardown')
        ->assertNoJavaScriptErrors();
});

test('a phone gets the story in one column and it fits the screen width', function () {
    visit('/')
        ->resize(390, 844)
        ->assertScript('document.querySelector(\'[data-testid="landing-flow"]\').getBoundingClientRect().width <= window.innerWidth', true)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertScript('Array.from(document.querySelectorAll(\'[data-testid^="landing-step-"] .fs-in\')).every((el) => getComputedStyle(el).gridTemplateColumns.split(" ").length === 1)', true)
        ->assertNoJavaScriptErrors();
});

test('the tool strip shows a product mark beside each AI tool name', function () {
    visit('/')
        ->assertScript('document.querySelectorAll(".strip .names > a svg").length', 6)
        ->assertNoJavaScriptErrors();
});

test('on a phone the hero flows into a readable demo and tools strip', function () {
    visit('/')
        ->resize(390, 844)
        ->assertScript('document.querySelector(".strip").getBoundingClientRect().top >= document.querySelector("[data-testid=landing-flow]").getBoundingClientRect().bottom - 1', true)
        ->assertScript('document.querySelector(\'[data-testid="landing-hero-cta"]\').getBoundingClientRect().bottom <= window.innerHeight', true)
        ->assertScript('document.querySelector(\'[data-testid="landing-flow"]\').getBoundingClientRect().height >= 260', true)
        ->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true)
        ->assertNoJavaScriptErrors();
});

test('the connect section copies the setup prompt and links to the setup guides', function () {
    visit(route('home'))
        ->assertNoJavaScriptErrors()
        ->assertSee('Connect your agent')
        ->assertSee('Share context between Claude Code and Cursor')
        ->assertScript('[...document.querySelectorAll(".navlinks a")].some((a) => a.getAttribute("href") === "/connect")', true)
        ->assertScript('document.querySelectorAll("#connect [data-testid=copy-prompt] svg").length', 4)
        ->assertScript('document.querySelector("#connect a.btn").getAttribute("href")', '/connect')
        ->assertScript('document.querySelectorAll(".sitemap > div:first-child a[href^=\"/connect/\"]").length', count(AiToolSetup::forCurrentEnvironment()->guides()));
});

test('the pricing demo can pause, resume and replay', function () {
    $page = visit('/')->resize(1440, 800);
    $page->click('[aria-label="Pause Pricing demo"]')
        ->assertPresent('[aria-label="Resume Pricing demo"]')
        ->click('[aria-label="Resume Pricing demo"]')
        ->assertPresent('[aria-label="Pause Pricing demo"]');
    $page->script('document.querySelector(".pricing-scene").getAnimations()[0].currentTime = 18400');
    $page->assertSeeIn('@landing-flow', 'Source: Pricing teardown')
        ->assertPresent('[aria-label="Pause Pricing demo"]')
        ->click('[aria-label="Replay Pricing demo"]')
        ->assertSeeIn('.pricing-caption', 'Marketing creates a pricing report.')
        ->assertNoJavaScriptErrors();
});

test('the project example and plugin lead to the campaign sign-off', function () {
    visit('/')->resize(390, 844)
        ->assertSeeIn('#artifacts .sc-answer', 'Source · User research · v3')
        ->assertSeeIn('#artifacts h2', 'One project.')
        ->assertSeeIn('#plugin .lede', 'Use in chat')
        ->assertScript('document.querySelectorAll("#use [role=tab]").length', 5)
        ->click('#tab-Design')
        ->assertSeeIn('#panel-Design h3', 'Launch page mockup')
        ->assertSeeIn('#use .workflow-change', 'Design changes the headline.')
        ->assertScript('document.querySelector("#tab-Design").getAttribute("aria-selected")', 'true')
        ->assertScript('document.querySelectorAll("#use [role=tabpanel]:not([hidden])").length', 1)
        ->assertScript('document.querySelector(".close").textContent.split("Your agent makes it, Artfct keeps it.").length', 2)
        ->assertNoJavaScriptErrors();
});
