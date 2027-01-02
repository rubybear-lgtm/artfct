<?php

use App\Services\Artifacts\HttpArtifactContentSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/*
 * RUB-719: the review page's "changes since" view reads one past version's
 * entrypoint from the Worker's source route. Real class, Http::fake.
 */

test('a past version is read from the Worker source route with the org token and the version', function () {
    configureOrgJwt();

    Http::fake([
        'worker.test/v1/artifacts/abc/source*' => Http::response([
            'id' => 'abc',
            'version' => 1,
            'current_version' => 2,
            'entrypoint' => 'index.html',
            'content' => '<p>Revenue grew 12% in Q3.</p>',
        ], 200),
    ]);

    $html = (new HttpArtifactContentSource('https://worker.test'))->fetchVersion('acme', 'abc', 1);

    expect($html)->toBe('<p>Revenue grew 12% in Q3.</p>');
    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://worker.test/v1/artifacts/abc/source?version=1'
            && str_starts_with($request->header('Authorization')[0] ?? '', 'Bearer ')
            && $request->method() === 'GET';
    });
});

test('a version the Worker does not have reads as null, not as an error', function () {
    configureOrgJwt();

    Http::fake([
        'worker.test/v1/artifacts/abc/source*' => Http::response(['error' => ['code' => 'version_not_found']], 404),
    ]);

    expect((new HttpArtifactContentSource('https://worker.test'))->fetchVersion('acme', 'abc', 9))->toBeNull();
});

test('a Worker refusal other than not-found throws so the page can say the version is unavailable', function () {
    configureOrgJwt();

    Http::fake([
        'worker.test/v1/artifacts/abc/source*' => Http::response(['error' => ['code' => 'payload_too_large']], 413),
    ]);

    (new HttpArtifactContentSource('https://worker.test'))->fetchVersion('acme', 'abc', 1);
})->throws(RequestException::class);

test('a source response without text content reads as null', function () {
    configureOrgJwt();

    Http::fake([
        'worker.test/v1/artifacts/abc/source*' => Http::response(['id' => 'abc'], 200),
    ]);

    expect((new HttpArtifactContentSource('https://worker.test'))->fetchVersion('acme', 'abc', 1))->toBeNull();
});
