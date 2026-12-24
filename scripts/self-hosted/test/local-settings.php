<?php

/**
 * Writes throwaway settings for scripts/self-hosted-local.sh. Runs inside the
 * web image so the host needs only Docker.
 */
[, $directory, $httpsPort, $dmzPort] = $argv;

$random = fn (int $bytes = 24): string => bin2hex(random_bytes($bytes));
$encode = fn (string $bytes): string => rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
$write = function (string $name, array $values) use ($directory): void {
    $lines = array_map(fn (string $key, string $value): string => "$key=$value", array_keys($values), $values);
    file_put_contents("$directory/$name", implode("\n", $lines)."\n");
};

$licenseKeys = sodium_crypto_sign_keypair();
$license = function (array $claims) use ($licenseKeys, $encode): string {
    $body = $encode(json_encode(['alg' => 'EdDSA', 'typ' => 'JWT'])).'.'.$encode(json_encode($claims));

    return $body.'.'.$encode(sodium_crypto_sign_detached($body, sodium_crypto_sign_secretkey($licenseKeys)));
};
$claims = ['org' => 'acme-health', 'features' => ['sso_scim', 'regulated_mode', 'siem_export', 'retention_legal_hold'], 'max_builders' => 25];

$signingKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($signingKey, $signingPem);

$idpKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($idpKey, $idpPem);
openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => 'mock-idp'], $idpKey), null, $idpKey, 30), $idpCertificate);

$app = "https://artfct.localhost:$httpsPort";
$database = $random();
$storage = $random();
$polisApiKey = $random();
$polisVerifier = $random();
$shared = array_map(fn (): string => $random(), array_flip([
    'ARTFCT_ARTIFACT_TOKEN_SECRET', 'ARTFCT_JWKS_WRITE_SECRET', 'ARTFCT_REVOCATION_WRITE_SECRET', 'ARTFCT_LIMITS_WRITE_SECRET',
    'ARTFCT_GOVERNANCE_SECRET', 'ARTFCT_WORKER_EVENT_SECRET', 'ARTFCT_VISITOR_KEY_SECRET',
])) + ['ARTFCT_ARTIFACT_ORIGIN_SUFFIX' => ".artfct-sandbox.localhost:$httpsPort", 'ARTFCT_ARTIFACT_DB_ENABLED' => 'true'];

$write('compose.env', [
    'ARTFCT_HTTPS_PORT' => $httpsPort,
    'ARTFCT_DMZ_PORT' => $dmzPort,
    'ARTFCT_DB_PASSWORD' => $database,
    'ARTFCT_S3_SECRET' => $storage,
    'ARTFCT_LICENSE_KEY' => $license($claims + ['exp' => time() + 30 * 86400]),
]);
$write('license.env', [
    'TEST_LICENSE_PUBLIC_KEY' => base64_encode(sodium_crypto_sign_publickey($licenseKeys)),
    'LICENSE_EXPIRED' => $license($claims + ['exp' => time() - 45 * 86400]),
    'LICENSE_FORGED' => $license($claims + ['exp' => time() + 30 * 86400]).'x',
]);
$write('web.env', $shared + [
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_URL' => $app,
    'DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'postgres', 'DB_PORT' => '5432', 'DB_DATABASE' => 'artfct', 'DB_USERNAME' => 'artfct', 'DB_PASSWORD' => $database,
    'QUEUE_CONNECTION' => 'database', 'SESSION_DRIVER' => 'database', 'CACHE_STORE' => 'database', 'MAIL_MAILER' => 'log',
    'ARTFCT_SETUP_TOKEN' => $random(),
    'POLIS_BASE_URL' => "https://polis.localhost:$httpsPort",
    'POLIS_INTERNAL_URL' => 'http://polis:5225',
    'POLIS_WEBHOOK_URL' => 'http://web:8080/webhooks/polis',
    'POLIS_API_KEY' => $polisApiKey, 'POLIS_CLIENT_SECRET_VERIFIER' => $polisVerifier, 'POLIS_WEBHOOK_SECRET' => $random(),
    'ORG_JWT_ISSUER' => $app, 'ORG_JWT_AUDIENCE' => 'artfct-engine', 'ORG_JWT_KID' => 'self-hosted-1', 'ORG_JWT_PRIVATE_KEY_B64' => base64_encode($signingPem),
    'ARTFCT_WORKER_BASE_URL' => 'http://engine:8080', 'ARTFCT_WORKER_PUBLIC_BASE_URL' => $app,
    'INDEXING_ENABLED' => 'true', 'INDEXING_RENDERER_URL' => 'http://renderer:3000',
    'INDEXING_EMBEDDINGS_URL' => 'http://models:8000/v1/embeddings', 'INDEXING_EMBEDDINGS_MODEL' => 'mock', 'INDEXING_RERANKER_URL' => 'http://models:8000/rerank',
]);
$write('engine.env', $shared + [
    'ARTFCT_DATABASE_URL' => "postgres://artfct:$database@postgres:5432/artfct",
    'ARTFCT_STORAGE_URL' => 's3://artfct',
    'AWS_ENDPOINT' => 'http://minio:9000', 'AWS_ACCESS_KEY_ID' => 'artfct', 'AWS_SECRET_ACCESS_KEY' => $storage, 'AWS_REGION' => 'us-east-1',
    'AWS_ALLOW_HTTP' => 'true', 'AWS_VIRTUAL_HOSTED_STYLE_REQUEST' => 'false',
    'ARTFCT_PUBLIC_BASE_URL' => $app, 'ARTFCT_APP_ORIGIN' => $app,
    'ARTFCT_JWT_ISSUER' => $app, 'ARTFCT_JWT_AUDIENCE' => 'artfct-engine',
    'ARTFCT_WORKER_EVENT_URL' => 'http://web:8080/internal/worker-events',
]);
$write('polis.env', [
    // Without it Next.js listens only on the container's own address.
    'HOSTNAME' => '0.0.0.0',
    'DB_ENGINE' => 'sql', 'DB_TYPE' => 'postgres', 'DB_URL' => "postgres://artfct:$database@postgres:5432/polis",
    'JACKSON_API_KEYS' => $polisApiKey, 'API_KEYS' => $polisApiKey, 'CLIENT_SECRET_VERIFIER' => $polisVerifier,
    'EXTERNAL_URL' => "https://polis.localhost:$httpsPort", 'NEXTAUTH_URL' => "https://polis.localhost:$httpsPort", 'NEXTAUTH_SECRET' => $random(),
    'DB_ENCRYPTION_KEY' => $random(16), 'SAML_AUDIENCE' => 'https://saml.artfct.dev', 'DO_NOT_TRACK' => '1',
]);
$write('idp.env', [
    'APP_URL' => "https://idp.localhost:$httpsPort", 'ENTITY_ID' => 'https://mock-idp.test/entity',
    'PUBLIC_KEY' => base64_encode($idpCertificate), 'PRIVATE_KEY' => base64_encode($idpPem),
]);
