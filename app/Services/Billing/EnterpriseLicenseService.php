<?php

namespace App\Services\Billing;

use App\Enums\LicenseStatus;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Verifies offline Ed25519-signed Enterprise license JWTs using PHP's built-in
 * `ext-sodium`. Never phones home. Any malformed token, wrong algorithm, bad
 * key, or invalid signature fails closed to `LicenseStatus::Invalid`.
 */
final class EnterpriseLicenseService
{
    public const DEFAULT_GRACE_DAYS = 30;

    public const FEATURE_SSO_SCIM = 'sso_scim';

    public const FEATURE_REGULATED_MODE = 'regulated_mode';

    public const FEATURE_SIEM_EXPORT = 'siem_export';

    public const FEATURE_RETENTION_LEGAL_HOLD = 'retention_legal_hold';

    public function current(?CarbonInterface $now = null): LicenseState
    {
        $token = trim((string) config('artfct.license.token', ''));
        $publicKey = trim((string) config('artfct.license.public_key', ''));
        $graceDays = max(0, (int) config('artfct.license.grace_days', self::DEFAULT_GRACE_DAYS));

        return $this->verify($token, $publicKey, $graceDays, $now);
    }

    public function verify(
        string $token,
        string $publicKeyBase64,
        int $graceDays = self::DEFAULT_GRACE_DAYS,
        ?CarbonInterface $now = null,
    ): LicenseState {
        if ($token === '') {
            return new LicenseState(LicenseStatus::Unconfigured);
        }

        if ($publicKeyBase64 === '') {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License public key is not configured.');
        }

        $publicKey = base64_decode($publicKeyBase64, true);
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License public key is invalid.');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License token format is invalid.');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $headerJson = $this->base64UrlDecode($headerB64);
        $payloadJson = $this->base64UrlDecode($payloadB64);
        $signature = $this->base64UrlDecode($signatureB64);

        if ($headerJson === null || $payloadJson === null || $signature === null) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License token encoding is invalid.');
        }

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License signature length is invalid.');
        }

        try {
            $header = json_decode($headerJson, true, 16, JSON_THROW_ON_ERROR);
            $payload = json_decode($payloadJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License JSON is malformed.');
        }

        if (! is_array($header) || ($header['alg'] ?? null) !== 'EdDSA') {
            return new LicenseState(LicenseStatus::Invalid, reason: 'Unsupported license signing algorithm.');
        }

        if (! is_array($payload)) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License payload is invalid.');
        }

        $signingInput = $headerB64.'.'.$payloadB64;
        if (! sodium_crypto_sign_verify_detached($signature, $signingInput, $publicKey)) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License signature verification failed.');
        }

        $exp = $payload['exp'] ?? null;
        $rawFeatures = $payload['features'] ?? null;
        if (! is_int($exp) || ! is_array($rawFeatures)) {
            return new LicenseState(LicenseStatus::Invalid, reason: 'License token is missing required claims.');
        }

        $current = $now !== null ? CarbonImmutable::instance($now)->utc() : CarbonImmutable::now('UTC');

        if (isset($payload['nbf'])) {
            if (! is_int($payload['nbf'])) {
                return new LicenseState(LicenseStatus::Invalid, reason: 'License nbf claim is invalid.');
            }
            if ($current->getTimestamp() < $payload['nbf']) {
                return new LicenseState(LicenseStatus::Invalid, reason: 'License token is not yet valid.');
            }
        }

        $features = [];
        foreach ($rawFeatures as $feature) {
            if (! is_string($feature) || $feature === '') {
                return new LicenseState(LicenseStatus::Invalid, reason: 'License features claim must contain non-empty strings.');
            }
            $features[] = $feature;
        }

        $maxBuilders = null;
        if (array_key_exists('max_builders', $payload) && $payload['max_builders'] !== null) {
            if (! is_int($payload['max_builders']) || $payload['max_builders'] <= 0) {
                return new LicenseState(LicenseStatus::Invalid, reason: 'License max_builders claim must be a positive integer.');
            }
            $maxBuilders = $payload['max_builders'];
        }
        $org = isset($payload['org']) && is_string($payload['org']) ? $payload['org'] : null;

        $expiresAt = CarbonImmutable::createFromTimestampUTC($exp);

        if ($current->lessThanOrEqualTo($expiresAt)) {
            return new LicenseState(
                status: LicenseStatus::Valid,
                features: $features,
                maxBuilders: $maxBuilders,
                expiresAt: $expiresAt,
                daysRemaining: (int) ceil(max(0, $current->diffInSeconds($expiresAt, false)) / 86400),
                org: $org,
            );
        }

        $graceEndsAt = $expiresAt->addDays(max(0, $graceDays));
        if ($current->lessThanOrEqualTo($graceEndsAt)) {
            $daysLeft = max(1, (int) ceil(max(0, $current->diffInSeconds($graceEndsAt, false)) / 86400));

            return new LicenseState(
                status: LicenseStatus::GracePeriod,
                features: $features,
                maxBuilders: $maxBuilders,
                expiresAt: $expiresAt,
                daysRemaining: $daysLeft,
                org: $org,
                reason: 'Enterprise license expired; grace period active.',
            );
        }

        return new LicenseState(
            status: LicenseStatus::Expired,
            features: $features,
            maxBuilders: $maxBuilders,
            expiresAt: $expiresAt,
            daysRemaining: 0,
            org: $org,
            reason: 'Enterprise license expired beyond the grace window. Existing artifacts remain readable.',
        );
    }

    /**
     * Deterministic Ed25519 signer for tests and offline licensing tooling.
     *
     * @param  array<string, mixed>  $payload
     */
    public function sign(array $payload, string $secretKeyBase64): string
    {
        $secretKey = base64_decode($secretKeyBase64, true);
        if (! is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new \InvalidArgumentException('Invalid Ed25519 secret key.');
        }

        $headerB64 = $this->base64UrlEncode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payloadB64 = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signingInput = $headerB64.'.'.$payloadB64;
        $signature = sodium_crypto_sign_detached($signingInput, $secretKey);

        return $signingInput.'.'.$this->base64UrlEncode($signature);
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $encoded): ?string
    {
        if ($encoded === '' || preg_match('/\A[A-Za-z0-9_-]+\z/', $encoded) !== 1) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/');
        $remainder = strlen($padded) % 4;
        if ($remainder > 0) {
            $padded .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
