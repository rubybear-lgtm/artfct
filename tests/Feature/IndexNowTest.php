<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config([
        'services.indexnow.key' => '50d96f4c059cd7c2cc3a3478915e491e',
        'services.indexnow.endpoint' => 'https://api.indexnow.org/indexnow',
        'services.indexnow.enabled' => true,
        'app.url' => 'https://artfct.dev',
    ]);
});

test('the indexnow key file returns the exact key as plain text', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    $response = $this->get('/'.$key.'.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8');

    expect($response->getContent())->toBe($key);
});

test('a wrong or empty indexnow key path returns 404', function () {
    $this->get('/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.txt')->assertNotFound();

    config(['services.indexnow.key' => '']);

    $this->get('/50d96f4c059cd7c2cc3a3478915e491e.txt')->assertNotFound();
});

test('indexnow ping --force submits the sitemap payload and accepts 200 and 202', function () {
    Http::fake([
        'api.indexnow.org/indexnow' => Http::sequence()
            ->push('', 200)
            ->push('', 202),
    ]);

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--url' => ['https://artfct.dev/', 'https://artfct.dev/docs'],
    ])->assertSuccessful();

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--url' => ['https://artfct.dev/blog'],
    ])->assertSuccessful();

    Http::assertSentCount(2);

    Http::assertSent(function ($request): bool {
        $payload = $request->data();

        return $request->url() === 'https://api.indexnow.org/indexnow'
            && $payload['host'] === 'artfct.dev'
            && $payload['key'] === '50d96f4c059cd7c2cc3a3478915e491e'
            && $payload['keyLocation'] === 'https://artfct.dev/50d96f4c059cd7c2cc3a3478915e491e.txt'
            && $payload['urlList'] === ['https://artfct.dev/', 'https://artfct.dev/docs'];
    });
});

test('indexnow ping --dry-run sends zero HTTP requests', function () {
    Http::fake();

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--dry-run' => true,
        '--url' => ['https://artfct.dev/'],
    ])
        ->expectsOutputToContain('"host":"artfct.dev"')
        ->assertSuccessful();

    Http::assertNothingSent();
});

test('indexnow ping skips outside production by default', function () {
    Http::fake();

    expect(app()->environment())->not->toBe('production');

    $this->artisan('indexnow:ping')
        ->expectsOutputToContain('Skipping IndexNow: not production')
        ->assertSuccessful();

    Http::assertNothingSent();
});

test('indexnow ping logs a warning and exits 0 on failure, or 1 with --strict', function () {
    Http::fake([
        'api.indexnow.org/indexnow' => Http::response('nope', 500),
    ]);

    Log::spy();

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--url' => ['https://artfct.dev/'],
    ])->assertSuccessful();

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
        return $message === 'IndexNow rejected a submission' && ($context['status'] ?? null) === 500;
    })->once();

    Http::fake(fn () => throw new ConnectionException('timed out'));

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--strict' => true,
        '--url' => ['https://artfct.dev/'],
    ])->assertFailed();
});

test('indexnow ping without --url submits the same locs as the sitemap', function () {
    Http::fake([
        'api.indexnow.org/indexnow' => Http::response('', 200),
    ]);

    $sitemapXml = simplexml_load_string($this->get(route('sitemap'))->assertOk()->getContent());
    $sitemapLocs = [];

    foreach ($sitemapXml->url as $url) {
        $sitemapLocs[] = (string) $url->loc;
    }

    $this->artisan('indexnow:ping', ['--force' => true])->assertSuccessful();

    Http::assertSent(function ($request) use ($sitemapLocs): bool {
        return $request->data()['urlList'] === $sitemapLocs;
    });
});
