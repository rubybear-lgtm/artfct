#!/bin/sh
# The tenant isolation and MCP suites, against a running self-hosted stack.
set -eu
cd /app

echo "==> Tenant isolation"
node scripts/tenant-isolation-e2e.mjs

echo "==> MCP"
# The seeder refuses to run in production, which is what the image says it is.
APP_ENV=local php artisan synthetic:seed --slug=zz-mcp-e2e --laravel-only --target=local --quiet-token --no-interaction
php artisan tinker --execute '
    $admin = App\Models\User::where("email", "admin@northwind.example")->firstOrFail();
    $admin->forceFill(["password" => env("SUITE_PASSWORD"), "email_verified_at" => now()])->save();
    foreach (["zz-mcp-e2e", "zz-mcp-e2e-b"] as $slug) {
        $team = App\Models\Team::where("slug", $slug)->firstOrFail();
        $team->memberships()->firstOrCreate(["user_id" => $admin->id], ["role" => App\Enums\TeamRole::Admin]);
        App\Services\Billing\OrgLimitsWriter::default()->push($team) || throw new RuntimeException("limits push failed for $slug");
    }
'
MCP_LIVE_BASE_URL="$ISO_LARAVEL_URL" MCP_LIVE_EXPECTED_ORG_A=zz-mcp-e2e MCP_LIVE_EXPECTED_ORG_B=zz-mcp-e2e-b \
    MCP_LIVE_DEV_LOGIN_EMAIL=admin@northwind.example MCP_LIVE_PASSWORD="$SUITE_PASSWORD" MCP_LIVE_INDEXING_ENABLED=1 MCP_LIVE_ARTIFACT_DATA=1 \
    node scripts/mcp-live-smoke.mjs
