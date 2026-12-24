<?php

namespace App\Services\Polis;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Polis's admin API (`/api/v1/sso`), used to show and manage an org's SSO
 * connection from Laravel. The tenant is the org slug and the product is
 * always `artfct`. Authenticated with the Polis API key; fails closed when
 * Polis is not configured.
 */
class PolisAdminClient
{
    private const PRODUCT = 'artfct';

    /**
     * @return list<array{type: string, name: string}>
     */
    public function connections(string $tenant): array
    {
        $response = $this->http()->get($this->baseUrl().'/api/v1/sso', ['tenant' => $tenant, 'product' => self::PRODUCT])->throw();

        /** @var array<int|string, mixed> $connections */
        $connections = $response->json() ?? [];

        return collect($connections)
            ->filter(fn ($connection): bool => is_array($connection))
            ->map(fn (array $connection): array => [
                'type' => isset($connection['oidcProvider']) || isset($connection['oidcDiscoveryUrl']) ? 'OIDC' : 'SAML',
                'name' => (string) ($connection['name'] ?? $connection['idpMetadata']['provider'] ?? 'Identity provider'),
            ])->values()->all();
    }

    public function createSamlConnection(string $tenant, string $metadataUrl, string $redirectUrl): void
    {
        $this->createConnection($tenant, $redirectUrl, ['metadataUrl' => $metadataUrl]);
    }

    /**
     * For an identity provider that Polis cannot reach over the network.
     */
    public function createSamlConnectionFromXml(string $tenant, string $metadataXml, string $redirectUrl): void
    {
        $this->createConnection($tenant, $redirectUrl, ['encodedRawMetadata' => base64_encode($metadataXml)]);
    }

    public function createOidcConnection(string $tenant, string $discoveryUrl, string $clientId, #[\SensitiveParameter] string $clientSecret, string $redirectUrl): void
    {
        $this->createConnection($tenant, $redirectUrl, [
            'oidcDiscoveryUrl' => $discoveryUrl,
            'oidcClientId' => $clientId,
            'oidcClientSecret' => $clientSecret,
        ]);
    }

    /**
     * @return list<array{name: string, endpoint: string}>
     */
    public function directories(string $tenant): array
    {
        return collect($this->directoryRows($tenant))
            ->map(fn (array $directory): array => [
                'name' => (string) ($directory['name'] ?? 'Directory'),
                'endpoint' => (string) data_get($directory, 'scim.endpoint', ''),
            ])->values()->all();
    }

    /**
     * @return array{endpoint: string, secret: string} what the identity provider needs to push users
     */
    public function createDirectory(string $tenant, string $name, string $webhookUrl, #[\SensitiveParameter] string $webhookSecret): array
    {
        $directory = $this->http()->asJson()->post($this->baseUrl().'/api/v1/dsync', [
            'name' => $name,
            'tenant' => $tenant,
            'product' => self::PRODUCT,
            'type' => 'generic-scim-v2',
            'webhook_url' => $webhookUrl,
            'webhook_secret' => $webhookSecret,
        ])->throw();

        $endpoint = $directory->json('data.scim.endpoint');
        $secret = $directory->json('data.scim.secret');

        if (! is_string($endpoint) || ! is_string($secret)) {
            throw new RuntimeException('Polis returned no usable directory.');
        }

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    public function deleteDirectories(string $tenant): void
    {
        foreach ($this->directoryRows($tenant) as $directory) {
            $this->http()->delete($this->baseUrl().'/api/v1/dsync/'.rawurlencode((string) $directory['id']))->throw();
        }
    }

    /**
     * @param  array<string, string>  $provider
     */
    private function createConnection(string $tenant, string $redirectUrl, #[\SensitiveParameter] array $provider): void
    {
        $this->http()->asForm()->post($this->baseUrl().'/api/v1/sso', [
            'tenant' => $tenant,
            'product' => self::PRODUCT,
            'defaultRedirectUrl' => $redirectUrl,
            'redirectUrl' => json_encode([$redirectUrl]),
            ...$provider,
        ])->throw();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function directoryRows(string $tenant): array
    {
        $rows = $this->http()
            ->get($this->baseUrl().'/api/v1/dsync', ['tenant' => $tenant, 'product' => self::PRODUCT])
            ->throw()
            ->json('data');

        return array_values(array_filter(is_array($rows) ? $rows : [], is_array(...)));
    }

    public function deleteConnections(string $tenant): void
    {
        // Polis reads the tenant from the query string on DELETE, not the body.
        $this->http()->delete($this->baseUrl().'/api/v1/sso?'.http_build_query(['tenant' => $tenant, 'product' => self::PRODUCT]))->throw();
    }

    private function baseUrl(): string
    {
        $baseUrl = config('services.polis.internal_url') ?: config('services.polis.base_url');

        if (! $baseUrl || ! config('services.polis.api_key')) {
            throw new RuntimeException('services.polis.base_url and api_key must be configured to manage SSO connections.');
        }

        return rtrim((string) $baseUrl, '/');
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders(['Authorization' => 'Api-Key '.config('services.polis.api_key')])->acceptJson()->timeout(20);
    }
}
