<?php

use App\Services\Artifacts\ArtifactAccessLink;
use App\Services\WorkerEvents\WorkerEventSignature;
use Carbon\CarbonImmutable;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;

test('shared engine auth and signing vectors match PHP implementations', function () {
    $fixturePath = dirname(__DIR__).'/Fixtures/engine-auth-signing-vectors.json';
    $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);

    $now = (int) $fixture['now_unix'];
    $jwt = $fixture['jwt'];

    JWT::$timestamp = $now;
    try {
        $decoded = (array) JWT::decode($jwt['valid_token'], new Key(ORG_JWT_TEST_PUBLIC_KEY, 'RS256'));
        expect($decoded['iss'])->toBe($jwt['valid_claims']['iss'])
            ->and($decoded['aud'])->toBe($jwt['valid_claims']['aud'])
            ->and($decoded['org_id'])->toBe($jwt['valid_claims']['org_id'])
            ->and($decoded['user_id'])->toBe($jwt['valid_claims']['user_id'])
            ->and($decoded['role'])->toBe($jwt['valid_claims']['role'])
            ->and($decoded['scope'])->toBe($jwt['valid_claims']['scope'])
            ->and($decoded['jti'])->toBe($jwt['valid_claims']['jti']);

        expect(fn () => JWT::decode($jwt['expired_token'], new Key(ORG_JWT_TEST_PUBLIC_KEY, 'RS256')))
            ->toThrow(ExpiredException::class);
        expect(fn () => JWT::decode($jwt['tampered_token'], new Key(ORG_JWT_TEST_PUBLIC_KEY, 'RS256')))
            ->toThrow(SignatureInvalidException::class);
        expect(fn () => JWT::decode($jwt['unsigned_token'], new Key(ORG_JWT_TEST_PUBLIC_KEY, 'RS256')))
            ->toThrow(UnexpectedValueException::class);
    } finally {
        JWT::$timestamp = null;
    }

    $access = $fixture['access_token'];
    $link = new ArtifactAccessLink($access['secret'], '.artfct.dev', 60);
    $expiresAt = CarbonImmutable::createFromTimestamp((int) $access['expires_at_unix']);

    $legacyUrl = $link->forArtifact($access['tenant_slug'], $access['artifact_id'], $expiresAt);
    parse_str((string) parse_url((string) $legacyUrl, PHP_URL_QUERY), $legacyQuery);
    expect($legacyQuery['token'])->toBe($access['legacy_token']);

    $viewerUrl = $link->forArtifact(
        $access['tenant_slug'],
        $access['artifact_id'],
        $expiresAt,
        viewer: $access['viewer'],
        viewerSeesPrivate: (bool) $access['viewer_sees_private'],
    );
    parse_str((string) parse_url((string) $viewerUrl, PHP_URL_QUERY), $viewerQuery);
    expect($viewerQuery['token'])->toBe($access['viewer_token']);

    $emptySecretLink = new ArtifactAccessLink('', '.artfct.dev', 60);
    expect($emptySecretLink->forArtifact($access['tenant_slug'], $access['artifact_id'], $expiresAt))
        ->toBeNull();

    $event = $fixture['worker_event'];
    expect(WorkerEventSignature::sign($event['secret'], (int) $event['timestamp'], $event['body']))
        ->toBe($event['signature']);

    $verifier = new WorkerEventSignature($event['secret']);
    expect($verifier->verify((string) $event['timestamp'], $event['signature'], $event['body'], $now))
        ->toBeTrue();
    expect($verifier->verify((string) $event['timestamp'], substr($event['signature'], 0, -2).'00', $event['body'], $now))
        ->toBeFalse();

    $emptyVerifier = new WorkerEventSignature('');
    expect($emptyVerifier->verify((string) $event['timestamp'], $event['signature'], $event['body'], $now))
        ->toBeFalse();
});
