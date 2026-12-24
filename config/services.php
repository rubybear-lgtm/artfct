<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'signing_secret' => env('SLACK_SIGNING_SECRET'),
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'cloudflare_email' => [
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_EMAIL_API_TOKEN'),
    ],

    /*
    | Workers AI (embeddings, reranking) and Browser Rendering (spec 12,
    | RUB-316). One account-scoped token; see RUB-406 for the permissions
    | it needs (Workers AI Read/Run, Browser Rendering Edit).
    */
    'cloudflare' => [
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        'embeddings_model' => env('CLOUDFLARE_EMBEDDINGS_MODEL', '@cf/qwen/qwen3-embedding-0.6b'),
        'reranker_model' => env('CLOUDFLARE_RERANKER_MODEL', '@cf/baai/bge-reranker-base'),
    ],

    'oauth' => [
        // The authorization server's own issuer URL (RFC 8414). It must match
        // the host clients fetch the metadata from, so it is separate from the
        // org-token `iss` claim, which is a fixed contract with the Worker.
        'issuer' => env('OAUTH_ISSUER'),
    ],

    'org_jwt' => [
        // PEM, or base64 of the PEM (`ORG_JWT_PRIVATE_KEY_B64`) so it survives env-var line handling.
        'private_key' => env('ORG_JWT_PRIVATE_KEY_B64')
            ? (string) base64_decode((string) env('ORG_JWT_PRIVATE_KEY_B64'), true)
            : env('ORG_JWT_PRIVATE_KEY'),
        'kid' => env('ORG_JWT_KID'),
        'issuer' => env('ORG_JWT_ISSUER', 'https://artfct.dev'),
        'audience' => env('ORG_JWT_AUDIENCE', 'artfct-engine'),
        'worker_base_url' => env('ARTFCT_WORKER_BASE_URL'),
        'revocation_write_secret' => env('ARTFCT_REVOCATION_WRITE_SECRET'),
        'jwks_write_secret' => env('ARTFCT_JWKS_WRITE_SECRET'),
    ],

    'stripe' => [
        'secret' => env('STRIPE_SECRET_KEY'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Retired: per-seat Team price. Look up flat Pro/Team prices by
        // lookup_key via config('billing.price_lookup_keys') instead.
        // STRIPE_TEAM_PRICE_ID may still exist in Railway until archived.
    ],

    'polis' => [
        'base_url' => env('POLIS_BASE_URL'),
        // Where this app itself reaches Polis, and where Polis reaches this
        // app, when their public addresses do not work from inside the network.
        // Browsers always use base_url.
        'internal_url' => env('POLIS_INTERNAL_URL'),
        'webhook_url' => env('POLIS_WEBHOOK_URL'),
        'api_key' => env('POLIS_API_KEY'),
        'client_secret_verifier' => env('POLIS_CLIENT_SECRET_VERIFIER'),
        'webhook_secret' => env('POLIS_WEBHOOK_SECRET'),
        // Self-hosted only: identity provider hosts, comma separated, that
        // Polis may reach on a private network. Every other host must resolve
        // to a public address (App\Rules\PublicHttpsUrl).
        'private_idp_hosts' => array_values(array_filter(array_map(
            fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env('ARTFCT_PRIVATE_IDP_HOSTS', '')),
        ))),
    ],

    'authkit' => [
        // The passwordless dev login is off unless explicitly enabled, and it also
        // needs a loopback or .test host (see AuthKitDevLoginController, RUB-460).
        'dev_login_enabled' => (bool) env('AUTHKIT_DEV_LOGIN_ENABLED', false),
        // Comma-separated email domains allowed through the non-production dev login.
        // Empty means unrestricted (local and tests).
        'dev_login_domains' => array_filter(explode(',', (string) env('AUTHKIT_DEV_LOGIN_DOMAINS', ''))),
    ],

    'worker' => [
        'base_url' => env('ARTFCT_WORKER_BASE_URL'),
        'public_base_url' => env('ARTFCT_WORKER_PUBLIC_BASE_URL'),
        'org_token' => env('ARTFCT_ORG_TOKEN'),
        'limits_write_secret' => env('ARTFCT_LIMITS_WRITE_SECRET'),
        'governance_secret' => env('ARTFCT_GOVERNANCE_SECRET'),
    ],

    'artifact_access' => [
        // Shared HMAC secret for isolated-origin artifact links (spec 05),
        // matching the Worker's `ARTFCT_ARTIFACT_TOKEN_SECRET` binding by
        // name. Unset fails closed: no link is minted.
        'token_secret' => env('ARTFCT_ARTIFACT_TOKEN_SECRET'),
        // Mirrors the Worker's `ARTFCT_ARTIFACT_ORIGIN_SUFFIX` override
        // (staging folds its marker into the label: `--stg.artfct.dev`).
        // Unset keeps the production default.
        'origin_suffix' => env('ARTFCT_ARTIFACT_ORIGIN_SUFFIX', '.artfct.dev'),
        // How long a minted link stays valid; the Worker rejects a token at
        // or past its expiry.
        'token_ttl_minutes' => (int) env('ARTFCT_ARTIFACT_TOKEN_TTL_MINUTES', 60),
    ],

    // The Claude plugin the pasted setup prompt installs in Claude Code
    // (RUB-545). `tag` pins the install to a reviewed release of the plugin
    // repository; it stays unset until that tag exists, and the prompt then
    // installs from the repository's default branch.
    'artfct_plugin' => [
        'marketplace' => env('ARTFCT_PLUGIN_MARKETPLACE', 'artfct-dev/artfct-plugin'),
        'tag' => env('ARTFCT_PLUGIN_TAG'),
    ],

    'worker_events' => [
        'secret' => env('ARTFCT_WORKER_EVENT_SECRET'),
    ],

    'workos' => [
        'client_id' => env('WORKOS_CLIENT_ID'),
        'secret' => env('WORKOS_API_KEY'),
        'redirect_url' => env('WORKOS_REDIRECT_URL'),
        'staff_organization_id' => env('WORKOS_STAFF_ORGANIZATION_ID'),
    ],

    // OpenAI plugin portal domain verification (Spec 22 / RUB-606). Empty
    // serves 404 from `/.well-known/openai-apps-challenge`; set per
    // environment from the portal-issued value at submission time.
    'openai' => [
        'apps_challenge' => env('OPENAI_APPS_CHALLENGE'),
    ],

    // IndexNow ownership key and submit endpoint. The key is a public
    // verification token (hosted at /{key}.txt), not a secret. Valid keys are
    // 8–128 characters of [A-Za-z0-9-] (IndexNowKey); invalid values fail closed.
    'indexnow' => [
        'key' => env('INDEXNOW_KEY', '50d96f4c059cd7c2cc3a3478915e491e'),
        'endpoint' => env('INDEXNOW_ENDPOINT', 'https://api.indexnow.org/indexnow'),
        'enabled' => (bool) env('INDEXNOW_ENABLED', true),
    ],

];
