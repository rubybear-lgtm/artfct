<?php

use App\Support\AiToolSetup;

test('the landing page hero stage plays the whole story', function () {
    visit('/')
        ->assertNoJavaScriptErrors()
        ->assertPresent('@landing-flow')
        ->assertScript('document.querySelectorAll(\'[data-testid="landing-flow"] img\').length', 4)
        ->assertScript('document.querySelectorAll(\'[data-testid="landing-flow"] .fs-win\').length', 1);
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
        ->assertScript('document.querySelector(".strip").getBoundingClientRect().bottom <= window.innerHeight + 1', true)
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
    $page->script('document.querySelector("[data-testid=landing-flow] .motion-scene").getAnimations()[0].finish()');
    $page->assertPresent('[aria-label="Replay Pricing demo"]')
        ->assertSeeIn('@landing-flow', 'Source: Pricing teardown')
        ->click('[aria-label="Replay Pricing demo"]')
        ->assertPresent('[aria-label="Pause Pricing demo"]')
        ->assertNoJavaScriptErrors();
});

test('the checkout example and plugin lead to a single campaign sign-off', function () {
    visit('/')->resize(390, 844)
        ->assertSeeIn('#artifacts .sc-answer', 'Source · Checkout research · v3')
        ->assertSeeIn('#plugin .lede', 'Use in chat')
        ->assertScript('document.querySelectorAll("#use [role=tab]").length', 5)
        ->click('#tab-Design')
        ->assertSeeIn('#panel-Design h3', 'Launch page mockup')
        ->assertScript('document.querySelector("#tab-Design").getAttribute("aria-selected")', 'true')
        ->assertScript('document.querySelectorAll("#use [role=tabpanel]:not([hidden])").length', 1)
        ->assertScript('document.querySelector("main").textContent.split("Your agent makes it, Artfct keeps it.").length', 2)
        ->assertNoJavaScriptErrors();
});
