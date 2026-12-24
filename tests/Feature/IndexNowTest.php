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

test('an INDEXNOW_KEY override with UUID-style characters is served at that path', function () {
    $key = 'EdD8dkmd-NLlx-REi2-LkhJ-jYOH2kyQbJqM';

    config(['services.indexnow.key' => $key]);

    $this->get('/'.$key.'.txt')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
        ->assertSee($key, escape: false);

    // Specific marketing .txt routes stay their own handlers under the broader pattern.
    $this->get('/llms-full.txt')->assertOk();
    $this->get('/llms.txt')->assertOk();
    $this->get('/robots.txt')->assertOk();
});

test('an invalid INDEXNOW_KEY format is not served', function () {
    config(['services.indexnow.key' => 'short']);

    $this->get('/short.txt')->assertNotFound();

    config(['services.indexnow.key' => 'has_underscore_chars']);

    $this->get('/has_underscore_chars.txt')->assertNotFound();
});

test('the indexnow key file returns 404 when IndexNow is disabled', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    config(['services.indexnow.enabled' => false]);

    $this->get('/'.$key.'.txt')->assertNotFound();
});

test('indexnow ping --force submits the sitemap payload and accepts 200 and 202', function () {
    $key = 'EdD8dkmd-NLlx-REi2-LkhJ-jYOH2kyQbJqM';
    config(['services.indexnow.key' => $key]);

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

    Http::assertSent(function ($request) use ($key): bool {
        $payload = $request->data();

        return $request->url() === 'https://api.indexnow.org/indexnow'
            && $payload['host'] === 'artfct.dev'
            && $payload['key'] === $key
            && $payload['keyLocation'] === 'https://artfct.dev/'.$key.'.txt'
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

test('indexnow ping --require-live-key skips when the key file is not live', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    Http::fake([
        'artfct.dev/'.$key.'.txt' => Http::response('not-found', 404),
        'api.indexnow.org/indexnow' => Http::response('', 200),
    ]);

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--require-live-key' => true,
        '--url' => ['https://artfct.dev/'],
    ])
        ->expectsOutputToContain('Skipping IndexNow: key file not live')
        ->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://artfct.dev/'.$key.'.txt');
    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.indexnow.org/indexnow');
});

test('indexnow ping --require-live-key skips when the live body does not match', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    Http::fake([
        'artfct.dev/'.$key.'.txt' => Http::response('different-key-value-here', 200),
        'api.indexnow.org/indexnow' => Http::response('', 200),
    ]);

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--require-live-key' => true,
        '--url' => ['https://artfct.dev/'],
    ])
        ->expectsOutputToContain('Live key file body does not match INDEXNOW_KEY')
        ->expectsOutputToContain('Skipping IndexNow: key file not live')
        ->assertSuccessful();

    Http::assertNotSent(fn ($request): bool => $request->url() === 'https://api.indexnow.org/indexnow');
});

test('indexnow ping --require-live-key submits only after an exact live key match', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    Http::fake([
        'artfct.dev/'.$key.'.txt' => Http::response($key, 200),
        'api.indexnow.org/indexnow' => Http::response('', 200),
    ]);

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--require-live-key' => true,
        '--url' => ['https://artfct.dev/'],
    ])->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://artfct.dev/'.$key.'.txt');
    Http::assertSent(function ($request) use ($key): bool {
        $payload = $request->data();

        return $request->url() === 'https://api.indexnow.org/indexnow'
            && $payload['key'] === $key
            && $payload['keyLocation'] === 'https://artfct.dev/'.$key.'.txt';
    });
});

test('indexnow ping --live-key-wait retries until the key file becomes live', function () {
    $key = '50d96f4c059cd7c2cc3a3478915e491e';

    Http::fake([
        'artfct.dev/'.$key.'.txt' => Http::sequence()
            ->push('not-ready', 404)
            ->push($key, 200),
        'api.indexnow.org/indexnow' => Http::response('', 200),
    ]);

    $this->artisan('indexnow:ping', [
        '--force' => true,
        '--require-live-key' => true,
        // Small budget so the single retry sleeps ~1s instead of the 15s prod interval.
        '--live-key-wait' => 2,
        '--url' => ['https://artfct.dev/'],
    ])
        ->expectsOutputToContain('Key file not live yet')
        ->assertSuccessful();

    Http::assertSentCount(3);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.indexnow.org/indexnow');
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

test('a self-hosted deployment never tells IndexNow about itself', function () {
    $this->app->detectEnvironment(fn (): string => 'production');
    Http::fake();

    $this->artisan('indexnow:ping')->assertSuccessful();
    Http::assertSentCount(1);

    config(['artfct.self_hosted' => true]);

    $this->artisan('indexnow:ping')->assertSuccessful();
    $this->artisan('indexnow:ping', ['--force' => true])->assertSuccessful();
    Http::assertSentCount(1);
    $this->get('/50d96f4c059cd7c2cc3a3478915e491e.txt')->assertNotFound();
});
