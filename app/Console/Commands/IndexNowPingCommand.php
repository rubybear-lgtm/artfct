<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\IndexNowKey;
use App\Support\SitemapUrls;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Submits the canonical public sitemap URLs to IndexNow so Bing and other
 * participating engines learn about adds and updates without waiting on crawl.
 */
#[Signature('indexnow:ping {--dry-run : Print the payload without submitting} {--force : Allow running outside production or when disabled} {--strict : Exit non-zero on HTTP or network failure} {--require-live-key : Skip submit unless keyLocation already returns this exact key} {--live-key-wait=0 : Seconds to poll keyLocation when --require-live-key is set} {--url=* : Submit these URLs instead of the full sitemap}')]
#[Description('Submit sitemap (or explicit) URLs to IndexNow')]
class IndexNowPingCommand extends Command
{
    private const int CHUNK_SIZE = 10_000;

    private const int LIVE_KEY_POLL_INTERVAL_SECONDS = 15;

    public function handle(SitemapUrls $sitemapUrls): int
    {
        $key = IndexNowKey::configured();
        $enabled = (bool) config('services.indexnow.enabled');
        $force = (bool) $this->option('force');
        $dryRun = (bool) $this->option('dry-run');
        $strict = (bool) $this->option('strict');
        $requireLiveKey = (bool) $this->option('require-live-key');
        $liveKeyWait = max(0, (int) $this->option('live-key-wait'));

        if (! $force) {
            if (! app()->isProduction()) {
                $this->components->info('Skipping IndexNow: not production (pass --force to override).');

                return self::SUCCESS;
            }

            if (! $enabled) {
                $this->components->info('Skipping IndexNow: services.indexnow.enabled is false.');

                return self::SUCCESS;
            }

            if ($key === '') {
                $this->components->info('Skipping IndexNow: INDEXNOW_KEY is empty or invalid.');

                return self::SUCCESS;
            }
        }

        if ($key === '') {
            $this->components->error('INDEXNOW_KEY is empty or invalid; cannot submit.');

            return $strict ? self::FAILURE : self::SUCCESS;
        }

        /** @var list<string> $explicit */
        $explicit = array_values(array_filter(
            array_map('strval', (array) $this->option('url')),
            static fn (string $url): bool => $url !== '',
        ));

        $urlList = $explicit !== [] ? $explicit : $sitemapUrls->locs();

        if ($urlList === []) {
            $this->components->info('No URLs to submit.');

            return self::SUCCESS;
        }

        $host = $this->hostFor($urlList);
        $keyLocation = 'https://'.$host.'/'.$key.'.txt';
        $endpoint = (string) config('services.indexnow.endpoint');
        $chunks = array_chunk($urlList, self::CHUNK_SIZE);
        $failed = false;

        // Post-release CI can finish before Railway serves the new revision.
        // Never advertise a keyLocation that is not already exact on the live host.
        if ($requireLiveKey && ! $dryRun && ! $this->waitForLiveKey($keyLocation, $key, $liveKeyWait)) {
            $this->components->warn('Skipping IndexNow: key file not live at '.$keyLocation);

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'IndexNow: %d URL(s) in %d chunk(s) for host %s%s',
            count($urlList),
            count($chunks),
            $host,
            $dryRun ? ' (dry-run)' : '',
        ));

        foreach ($chunks as $index => $chunk) {
            $payload = [
                'host' => $host,
                'key' => $key,
                'keyLocation' => $keyLocation,
                'urlList' => $chunk,
            ];

            if ($dryRun) {
                $this->line(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

                continue;
            }

            try {
                $response = Http::timeout(10)
                    ->acceptJson()
                    ->asJson()
                    ->post($endpoint, $payload);
            } catch (Throwable $exception) {
                $failed = true;
                Log::warning('IndexNow request failed', [
                    'chunk' => $index + 1,
                    'message' => $exception->getMessage(),
                ]);
                $this->components->warn('IndexNow network error: '.$exception->getMessage());

                continue;
            }

            $status = $response->status();

            if (! in_array($status, [200, 202], true)) {
                $failed = true;
                Log::warning('IndexNow rejected a submission', [
                    'chunk' => $index + 1,
                    'status' => $status,
                    'body' => $response->body(),
                ]);
                $this->components->warn("IndexNow HTTP {$status} for chunk ".($index + 1));

                continue;
            }

            $this->components->info('IndexNow accepted chunk '.($index + 1)." (HTTP {$status}).");
        }

        if ($failed && $strict) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Poll until the live host returns HTTP 200 with the exact key body, or the
     * wait budget is exhausted. A 200 with a different body is permanent config
     * drift (not a deploy race) and stops immediately.
     */
    private function waitForLiveKey(string $keyLocation, string $key, int $waitSeconds): bool
    {
        $deadline = microtime(true) + $waitSeconds;

        while (true) {
            $result = $this->probeLiveKey($keyLocation, $key);

            if ($result === 'match') {
                return true;
            }

            if ($result === 'mismatch') {
                $this->components->warn(
                    'Live key file body does not match INDEXNOW_KEY; Railway and GitHub vars/config diverge.',
                );

                return false;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            $remaining = (int) ceil($deadline - microtime(true));
            $sleep = min(self::LIVE_KEY_POLL_INTERVAL_SECONDS, max(1, $remaining));
            $this->components->info(sprintf(
                'Key file not live yet at %s; retrying in %ds (wait budget %ds).',
                $keyLocation,
                $sleep,
                $waitSeconds,
            ));
            sleep($sleep);
        }
    }

    /**
     * @return 'match'|'mismatch'|'missing'
     */
    private function probeLiveKey(string $keyLocation, string $key): string
    {
        try {
            $response = Http::timeout(10)->get($keyLocation);
        } catch (Throwable) {
            return 'missing';
        }

        if ($response->status() !== 200) {
            return 'missing';
        }

        return hash_equals($key, $response->body()) ? 'match' : 'mismatch';
    }

    /**
     * @param  list<string>  $urls
     */
    private function hostFor(array $urls): string
    {
        $fromApp = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (is_string($fromApp) && $fromApp !== '') {
            return $fromApp;
        }

        $fromUrl = parse_url($urls[0], PHP_URL_HOST);

        return is_string($fromUrl) ? $fromUrl : 'artfct.dev';
    }
}
