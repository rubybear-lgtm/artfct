<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Self-Hosted Deployment Mode
    |--------------------------------------------------------------------------
    |
    | When enabled, Artfct disables SaaS operator routes (`/ops`),
    | `OperatorSuppressionCase`, PostHog telemetry, and external font CDNs.
    |
    */
    'self_hosted' => (bool) env('ARTFCT_SELF_HOSTED', false),

    /*
    |--------------------------------------------------------------------------
    | First-Run Setup Token
    |--------------------------------------------------------------------------
    |
    | A self-hosted deployment without WorkOS asks for this value on `/setup`
    | before it creates the first admin. It needs at least 16 characters and
    | does nothing after setup.
    |
    */
    'setup_token' => (string) env('ARTFCT_SETUP_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Regulated / HIPAA Mode
    |--------------------------------------------------------------------------
    |
    | Forces zero-egress defaults: disables telemetry and external fonts,
    | hard-locks `allow_public_links=false` and `external_origins=[]`, caps
    | session/token TTLs to short windows, and emits JSONL audit lines to stdout.
    |
    */
    'regulated_mode' => (bool) env('ARTFCT_REGULATED_MODE', false),

    /*
    |--------------------------------------------------------------------------
    | Web Session Idle Timeout (minutes)
    |--------------------------------------------------------------------------
    |
    | Null disables explicit idle enforcement unless regulated mode is active,
    | in which case it defaults to 15 minutes.
    |
    */
    'session_idle_timeout_minutes' => env('ARTFCT_SESSION_IDLE_TIMEOUT_MINUTES') !== null && env('ARTFCT_SESSION_IDLE_TIMEOUT_MINUTES') !== ''
        ? (int) env('ARTFCT_SESSION_IDLE_TIMEOUT_MINUTES')
        : null,

    /*
    |--------------------------------------------------------------------------
    | Audit JSONL Stdout
    |--------------------------------------------------------------------------
    |
    | When enabled (or when regulated mode is active), every recorded audit
    | event is also written as one JSON line to stdout for SIEM ingestion.
    |
    */
    'audit_stdout' => (bool) env('ARTFCT_AUDIT_STDOUT', false),

    /*
    |--------------------------------------------------------------------------
    | Offline Enterprise License Verification (Ed25519)
    |--------------------------------------------------------------------------
    |
    | The license itself. The key that verifies it and the grace period are in
    | App\Services\Billing\EnterpriseLicenseService and cannot be configured.
    |
    */
    'license' => [
        'token' => (string) env('ARTFCT_LICENSE_KEY', ''),
    ],
];
