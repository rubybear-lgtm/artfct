<?php

use App\Support\AiToolSetup;
use App\Support\PublicPricing;

test('docs hydrates with every AI tool tab panel in the server HTML', function () {
    $html = $this->get(route('docs'))->assertOk()->getContent();
    $guideIds = collect(AiToolSetup::forCurrentEnvironment()->guides())->pluck('id')->all();

    expect($html)->toContain('data-server-rendered')
        ->and(substr_count($html, 'role="tabpanel"'))->toBe(21)
        ->and(count($guideIds))->toBe(21);

    foreach ($guideIds as $id) {
        expect($html)->toContain('id="'.$id.'-panel"');
    }

    expect(preg_match_all('/role="tabpanel"[^>]*\shidden|hidden[^>]*role="tabpanel"/', $html))->toBe(20)
        ->and($html)->toContain(PublicPricing::freePlanSentence());

    visit(route('docs'))
        ->assertSee(PublicPricing::freePlanSentence())
        ->click('#connect-codex')
        ->assertSee('codex mcp login artfct')
        ->assertScript('document.querySelectorAll("[role=tabpanel]").length', 21)
        ->assertScript('document.querySelectorAll("[role=tabpanel][hidden]").length', 20)
        ->assertNoJavaScriptErrors();
})->skip(fn () => getenv('TEST_INERTIA_SSR') !== 'true', 'Needs the Inertia SSR server (php artisan inertia:start-ssr) and TEST_INERTIA_SSR=true; without it nothing is hydrated.');

test('landing hydrates with Free limits and both billing periods in the server HTML', function () {
    $html = $this->get(route('home'))->assertOk()->getContent();

    expect($html)->toContain('data-server-rendered')
        ->and($html)->toContain(PublicPricing::freePlanSummary())
        ->and($html)->toContain('or $50/year (2 months free)')
        ->and($html)->toContain('or $490/year (2 months free)');

    visit(route('home'))
        ->assertSee(PublicPricing::freePlanSummary())
        ->assertSee('or $50/year (2 months free)')
        ->assertSee('or $490/year (2 months free)')
        ->assertNoJavaScriptErrors();
})->skip(fn () => getenv('TEST_INERTIA_SSR') !== 'true', 'Needs the Inertia SSR server (php artisan inertia:start-ssr) and TEST_INERTIA_SSR=true; without it nothing is hydrated.');
