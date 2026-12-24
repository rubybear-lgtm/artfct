<?php

declare(strict_types=1);

namespace App\Support;

/**
 * IndexNow ownership keys are public verification tokens: 8–128 characters
 * from [A-Za-z0-9-] (see https://www.indexnow.org/documentation). The route
 * and submissions both use this shape so an INDEXNOW_KEY override cannot
 * publish a keyLocation the key-file endpoint would 404.
 */
final class IndexNowKey
{
    public const string PATTERN = '[A-Za-z0-9-]{8,128}';

    public static function isValid(string $key): bool
    {
        return (bool) preg_match('/\A'.self::PATTERN.'\z/', $key);
    }

    /**
     * Configured key when it matches the IndexNow charset and length; otherwise
     * empty so callers fail closed instead of advertising an unreachable file.
     * A self-hosted deployment has none, because its host name is private.
     */
    public static function configured(): string
    {
        if (SelfHosted::isSelfHosted()) {
            return '';
        }

        $key = trim((string) config('services.indexnow.key'));

        return self::isValid($key) ? $key : '';
    }
}
