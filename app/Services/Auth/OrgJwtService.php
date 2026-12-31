<?php

namespace App\Services\Auth;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use UnexpectedValueException;

/**
 * Mints the RS256 JWTs the Worker verifies at the edge (spec 07). Laravel
 * signs; it never verifies its own tokens on the request path — that
 * happens entirely in the Worker against the published JWKS.
 *
 * Claims: `iss`, `aud`, `org_id`, `user_id`, `role`, `exp`, `jti` — the exact shape
 * `backend/src/lib.rs`'s `OrgJwtClaims` decodes.
 */
final class OrgJwtService
{
    public function __construct(
        private readonly string $privateKeyPem,
        private readonly string $kid,
        private readonly string $issuer = 'https://artfct.dev',
        private readonly string $audience = 'artfct-engine',
    ) {}

    /**
     * Builds the signer and registered-claim policy from configuration. Fails
     * closed when key material or the issuer/audience contract is missing.
     */
    public static function default(): self
    {
        $privateKey = config('services.org_jwt.private_key');
        $kid = config('services.org_jwt.kid');
        $issuer = rtrim((string) config('services.org_jwt.issuer'), '/');
        $audience = (string) config('services.org_jwt.audience');

        if (! is_string($privateKey) || $privateKey === '' || ! is_string($kid) || $kid === '' || $issuer === '' || $audience === '') {
            throw new RuntimeException(
                'services.org_jwt.private_key, services.org_jwt.kid, services.org_jwt.issuer, and services.org_jwt.audience must be configured to mint org tokens.',
            );
        }

        return new self($privateKey, $kid, $issuer, $audience);
    }

    /**
     * Mints a token for the given team/user/role, expiring `$ttlSeconds`
     * from now (default: 5 minutes, matching `sessionJwt`'s lifetime;
     * callers minting a longer-lived `orgToken` pass a larger value).
     *
     * @param  list<string>|null  $scopes  Optional least-privilege scope restriction.
     * @return array{token: string, jti: string, expires_at: Carbon}
     */
    public function mint(Team $team, User $user, TeamRole $role, int $ttlSeconds = 300, ?array $scopes = null, ?string $resource = null, ?string $actorId = null): array
    {
        $jti = (string) Str::uuid();
        $expiresAt = Carbon::now()->addSeconds($ttlSeconds);

        $claims = [
            'iss' => $this->issuer(),
            'aud' => $this->audience(),
            'org_id' => $team->slug,
            'user_id' => (string) $user->id,
            'role' => $role->value,
            'issued_at' => Carbon::now()->timestamp,
            'exp' => $expiresAt->timestamp,
            'jti' => $jti,
        ];

        if ($scopes !== null) {
            $claims['scope'] = implode(' ', $scopes);
        }

        if ($resource !== null) {
            $claims['resource'] = $resource;
        }

        if ($actorId !== null && $actorId !== '') {
            $claims['actor_id'] = $actorId;
        }

        $token = JWT::encode(
            $claims,
            $this->privateKeyPem,
            'RS256',
            $this->kid,
        );

        return [
            'token' => $token,
            'jti' => $jti,
            'expires_at' => $expiresAt,
        ];
    }

    /**
     * Mints a short-lived token for an org by slug, for server-to-Worker
     * calls made on behalf of a signed-in user (`$userId` is their id) or the
     * system (`'system'`). The Worker takes the org from this claim only.
     *
     * @param  list<string>  $scopes  Optional least-privilege scope restriction.
     *                                A server-side read that must see private
     *                                artifacts has to ask for
     *                                `artifacts:read_private` explicitly — the
     *                                Worker's private tier is not implied by the
     *                                org credential.
     * @return array{token: string, jti: string, expires_at: Carbon}
     */
    public function mintFor(string $orgSlug, string $userId, TeamRole $role, int $ttlSeconds = 300, array $scopes = [], ?string $actorId = null): array
    {
        $jti = (string) Str::uuid();
        $expiresAt = Carbon::now()->addSeconds($ttlSeconds);

        $claims = [
            'iss' => $this->issuer(),
            'aud' => $this->audience(),
            'org_id' => $orgSlug,
            'user_id' => $userId,
            'role' => $role->value,
            'issued_at' => Carbon::now()->timestamp,
            'exp' => $expiresAt->timestamp,
            'jti' => $jti,
        ];

        if ($scopes !== []) {
            $claims['scope'] = implode(' ', $scopes);
        }

        if ($actorId !== null && $actorId !== '') {
            $claims['actor_id'] = $actorId;
        }

        $token = JWT::encode(
            $claims,
            $this->privateKeyPem,
            'RS256',
            $this->kid,
        );

        return ['token' => $token, 'jti' => $jti, 'expires_at' => $expiresAt];
    }

    /**
     * Verifies a bearer token minted by {@see mint()} and returns its
     * claims. New for spec 13: the Worker's edge verification (spec 07)
     * is unchanged and remains the authority for the artifact-serving
     * path — this is a second, independent verifier for Laravel's own
     * `/api/search` endpoint, which needs to resolve the caller's org from
     * the credential without a round trip to the Worker. Derives the
     * public key from the private key already held (RSA public material
     * is not secret), so no separate key needs configuring.
     *
     * @return array{iss: string, aud: string, org_id: string, user_id: string, role: string, jti: string, scope?: string, resource?: string}
     *
     * @throws RuntimeException on an invalid, expired, or malformed token.
     */
    public function verify(string $token): array
    {
        $publicKeyPem = $this->derivePublicKey();

        try {
            $decoded = JWT::decode($token, new Key($publicKeyPem, 'RS256'));
        } catch (UnexpectedValueException $exception) {
            throw new RuntimeException("Invalid org token: {$exception->getMessage()}", previous: $exception);
        }

        if (! isset($decoded->iss, $decoded->aud)
            || ! hash_equals($this->issuer(), (string) $decoded->iss)
            || ! hash_equals($this->audience(), (string) $decoded->aud)) {
            throw new RuntimeException('Invalid org token: issuer or audience mismatch.');
        }

        $claims = [
            'iss' => (string) $decoded->iss,
            'aud' => (string) $decoded->aud,
            'org_id' => (string) $decoded->org_id,
            'user_id' => (string) $decoded->user_id,
            'role' => (string) $decoded->role,
            'jti' => (string) $decoded->jti,
        ];

        if (isset($decoded->scope)) {
            $claims['scope'] = (string) $decoded->scope;
        }

        if (isset($decoded->resource) && is_string($decoded->resource)) {
            $claims['resource'] = $decoded->resource;
        }

        if (isset($decoded->actor_id) && is_string($decoded->actor_id) && $decoded->actor_id !== '') {
            $claims['actor_id'] = $decoded->actor_id;
        }

        return $claims;
    }

    private function issuer(): string
    {
        return $this->issuer;
    }

    private function audience(): string
    {
        return $this->audience;
    }

    /**
     * The public key as a JWK (RFC 7517): `n` and `e` are base64url,
     * unpadded, the form the Worker's `DecodingKey::from_rsa_components`
     * expects. Contains no private material.
     *
     * @return array{kty: string, use: string, alg: string, kid: string, n: string, e: string}
     */
    public function jwk(): array
    {
        $privateKey = openssl_pkey_get_private($this->privateKeyPem);
        $details = $privateKey === false ? false : openssl_pkey_get_details($privateKey);

        if ($details === false || ! isset($details['rsa']['n'], $details['rsa']['e'])) {
            throw new RuntimeException('services.org_jwt.private_key is not a valid RSA private key.');
        }

        $encode = fn (string $binary): string => rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $this->kid,
            'n' => $encode($details['rsa']['n']),
            'e' => $encode($details['rsa']['e']),
        ];
    }

    private function derivePublicKey(): string
    {
        $privateKey = openssl_pkey_get_private($this->privateKeyPem);
        if ($privateKey === false) {
            throw new RuntimeException('services.org_jwt.private_key is not a valid RSA private key.');
        }

        $details = openssl_pkey_get_details($privateKey);
        if ($details === false || ! isset($details['key'])) {
            throw new RuntimeException('Failed to derive the public key from services.org_jwt.private_key.');
        }

        return $details['key'];
    }
}
