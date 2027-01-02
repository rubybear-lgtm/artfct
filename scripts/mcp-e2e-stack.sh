#!/usr/bin/env bash
# RUB-363: boots a full local stack for MCP end-to-end testing — Postgres
# (docker-compose.e2e.yml), Laravel (migrated against it, dev-login enabled,
# queue worker running), and a local `wrangler dev` Worker with Laravel's
# org-JWT signing key published to it (the real `auth:publish-jwks` command,
# not a test-only shim). Two synthetic orgs are seeded via the existing
# `synthetic:seed --laravel-only` command so a single admin user is a member
# of both, matching the pattern scripts/mcp-live-smoke.mjs already expects.
#
# Usage:
#   scripts/mcp-e2e-stack.sh up      # start everything, print exported env
#   scripts/mcp-e2e-stack.sh down    # stop everything, including Postgres
#   scripts/mcp-e2e-stack.sh run     # up, run mcp-live-smoke.mjs against it, down
#                                      (tenant isolation runs on Octane in CI, not here)
#   scripts/mcp-e2e-stack.sh isolation  # tenant isolation checks against a running stack (RUB-435)
#
# MCP_E2E_OCTANE=true serves Laravel with Octane (FrankenPHP, 4 resident
# workers) instead of PHP's built-in server, so the same suites double as a
# state-leak test: a worker that keeps one request's user, team or cache entry
# for the next one answers a later request differently. It needs the gitignored
# FrankenPHP binary, which `php artisan octane:install --server=frankenphp`
# downloads (and which also edits .gitignore: revert that, it is not part of
# this change).
#
# Never touches the developer's real .env or database: every Laravel process
# this script starts gets its config from exported environment variables
# (which phpdotenv does not override), and Postgres/Worker state lives under
# a throwaway state directory removed on `down`.
set -euo pipefail
cd "$(dirname "$0")/.."

STATE_DIR="$(pwd)/.mcp-e2e"
COMPOSE="docker compose -f docker-compose.e2e.yml"
WRANGLER="./node_modules/.bin/wrangler"
LARAVEL_PORT="${MCP_E2E_LARAVEL_PORT:-8990}"
WORKER_PORT="${MCP_E2E_WORKER_PORT:-8991}"
ORG_A_SLUG="zz-mcp-e2e"
ORG_B_SLUG="zz-mcp-e2e-b"
ADMIN_EMAIL="admin@northwind.example"

# Mint an org JWT via tinker. Fail loudly on empty output (RUB-471): swallowing
# tinker stderr and `tail -1` used to leave blank INTEGRATION_* tokens so the
# Rust sharing tests silently `Ok(())`-skipped and CI stayed green.
mint_org_jwt() {
    local name="$1"
    local php="$2"
    local token
    local output
    if ! output=$(php artisan tinker --execute "$php" 2>&1); then
        echo "❌ Failed to mint ${name}:" >&2
        echo "$output" >&2
        return 1
    fi
    token=$(printf '%s\n' "$output" | tail -1 | tr -d '[:space:]')
    if [ -z "$token" ] || [ "${#token}" -lt 20 ]; then
        echo "❌ ${name} mint produced an empty or too-short token:" >&2
        echo "$output" >&2
        return 1
    fi
    printf '%s' "$token"
}

up() {
    mkdir -p "$STATE_DIR"

    # CI provides Postgres as a native GitHub Actions service container
    # (faster than Docker-in-Docker); set MCP_E2E_EXTERNAL_POSTGRES=true and
    # the DB_* vars below to point at it instead of starting the local one.
    if [ "${MCP_E2E_EXTERNAL_POSTGRES:-false}" != "true" ]; then
        echo "==> Starting Postgres" >&2
        $COMPOSE up -d --wait
    fi

    # Ephemeral RSA key for org-JWT signing; never written to disk, never
    # reused between runs.
    ORG_JWT_PRIVATE_KEY_B64=$(openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:2048 2>/dev/null | base64 | tr -d '\n')
    export ORG_JWT_PRIVATE_KEY_B64
    export ORG_JWT_KID="mcp-e2e"
    export ORG_JWT_ISSUER="http://127.0.0.1:${LARAVEL_PORT}"
    export ORG_JWT_AUDIENCE="artfct-engine"
    export ARTFCT_WORKER_BASE_URL="http://127.0.0.1:${WORKER_PORT}"
    export ARTFCT_JWKS_WRITE_SECRET="mcp-e2e-jwks-$(openssl rand -hex 8)"
    export ARTFCT_REVOCATION_WRITE_SECRET="mcp-e2e-revocation-$(openssl rand -hex 8)"
    export ARTFCT_LIMITS_WRITE_SECRET="mcp-e2e-limits-$(openssl rand -hex 8)"
    export ARTFCT_GOVERNANCE_SECRET="mcp-e2e-governance-$(openssl rand -hex 8)"
    export ARTFCT_WORKER_EVENT_SECRET="mcp-e2e-event-$(openssl rand -hex 16)"
    export ARTFCT_WORKER_EVENT_URL="http://127.0.0.1:${LARAVEL_PORT}/internal/worker-events"
    export ARTFCT_VISITOR_KEY_SECRET="mcp-e2e-visitor-$(openssl rand -hex 16)"
    # The HMAC secret the Worker verifies isolated-origin artifact links with
    # (ARTFCT_ARTIFACT_TOKEN_SECRET in backend/src/lib.rs, mirrored by
    # App\Services\Artifacts\ArtifactAccessLink). Nothing used to set it, so
    # the Worker failed closed and no signed link could open against it. One
    # value per run, handed to the Worker through the same `--var` mechanism
    # as the other secrets and to the Rust integration test through the
    # state env file, so both sides sign and verify with the same key.
    export ARTFCT_ARTIFACT_TOKEN_SECRET="mcp-e2e-artifact-$(openssl rand -hex 16)"
    # The suffix the Worker derives an isolated origin from
    # (`<tenant-slug>--<artifact-id><suffix>`). Production's default is
    # `.artfct.dev`; passing it explicitly keeps the Worker and the
    # integration test on one value even if the caller's shell exports one.
    export ARTFCT_ARTIFACT_ORIGIN_SUFFIX="${ARTFCT_ARTIFACT_ORIGIN_SUFFIX:-.artfct.dev}"
    export DB_CONNECTION="pgsql"
    export DB_HOST="${MCP_E2E_DB_HOST:-127.0.0.1}"
    export DB_PORT="${MCP_E2E_DB_PORT:-55432}"
    export DB_DATABASE="${MCP_E2E_DB_DATABASE:-artfct_e2e}"
    export DB_USERNAME="${MCP_E2E_DB_USERNAME:-artfct}"
    export DB_PASSWORD="${MCP_E2E_DB_PASSWORD:-artfct}"
    export QUEUE_CONNECTION="database"
    export SESSION_DRIVER="database"
    export CACHE_STORE="database"
    export APP_ENV="local"
    # The sign-in limiter keys on the peer address, and in this stack every
    # caller is 127.0.0.1, so the isolation suite (many users, many consents)
    # would be throttled as one. Raised for the local stack only; the default
    # stays 20.
    export AUTH_THROTTLE_PER_MINUTE="${MCP_E2E_AUTH_THROTTLE_PER_MINUTE:-1000}"
    # Passed to the smoke as well, so its indexing expectations are derived from
    # the same value the app receives rather than guessed independently.
    export INDEXING_ENABLED="${MCP_E2E_INDEXING_ENABLED:-0}"
    export APP_URL="http://127.0.0.1:${LARAVEL_PORT}"
    export AUTHKIT_DEV_LOGIN_ENABLED="true"
    # Force the AuthKitClientContract binding to FakeAuthKitClient
    # (AppServiceProvider only picks RealAuthKitClient when these are all
    # set, and only skips that for APP_ENV=testing, not =local): a real
    # developer .env commonly has real WorkOS credentials, and without this
    # override /authenticate hands the dev-login stand-in's fake code to the
    # real WorkOS client, which rejects it with a 403.
    export WORKOS_CLIENT_ID=""
    export WORKOS_API_KEY=""
    export WORKOS_REDIRECT_URL=""
    : > "$STATE_DIR/env" # record the env this run used, for `run`'s child processes
    env | grep -E '^(ORG_JWT_|ARTFCT_|DB_|QUEUE_CONNECTION|SESSION_DRIVER|CACHE_STORE|APP_ENV|APP_URL|AUTHKIT_|WORKOS_|INDEXING_|AUTH_THROTTLE_)' > "$STATE_DIR/env"

    [ -n "${APP_KEY:-}" ] || export APP_KEY="base64:$(openssl rand -base64 32)"
    echo "APP_KEY=$APP_KEY" >> "$STATE_DIR/env"

    echo "==> Migrating Laravel against Postgres" >&2
    php artisan migrate --force --no-interaction

    echo "==> Starting local Worker (wrangler dev)" >&2
    (cd backend && ../"$WRANGLER" d1 migrations apply ARTIFACTS_DB --local --persist-to "$STATE_DIR/wrangler" >/dev/null)
    # `wrangler dev`'s local proxy replaces the request `Host` with the host it
    # infers from the first `routes` entry — `artfct.dev` here — so an isolated
    # `<slug>--<id>.artfct.dev` request can never reach the Worker, which is
    # the one thing the isolated-origin integration test exists to prove.
    # Nothing configurable turns that inference off (`dev.inferOriginFromRoutes`
    # is not a supported key, and `--routes` with no inferable host is an
    # error), so the dev session runs from the real config with the `routes`
    # block removed. Routes decide which hostnames reach the Worker at the
    # edge; the Worker's own routing is on the path, so this copy serves the
    # same code with the same bindings, vars and build command — it is derived
    # from wrangler.jsonc rather than duplicated, so the two cannot drift.
    # Nothing is parsed here on purpose: JSONC (comments, trailing commas) is
    # wrangler's problem, and a routes block this fails to strip is a loud
    # error rather than a silent Host rewrite.
    node -e '
        const fs = require("node:fs");
        const source = fs.readFileSync("backend/wrangler.jsonc", "utf8");
        const withoutRoutes = source.replace(/"routes"\s*:\s*\[[^\]]*\]\s*,?/s, "");
        if (/"routes"\s*:/.test(withoutRoutes)) throw new Error("the routes block survived the strip");
        fs.writeFileSync("backend/wrangler.e2e.jsonc",
            "// GENERATED by scripts/mcp-e2e-stack.sh: backend/wrangler.jsonc with its\n"
            + "// `routes` block removed, so `wrangler dev` stops replacing the request\n"
            + "// Host with the host of the first route. Do not edit; not for deploy.\n"
            + withoutRoutes);
    '
    (
        cd backend
        ../"$WRANGLER" dev --config wrangler.e2e.jsonc --local --port "$WORKER_PORT" --persist-to "$STATE_DIR/wrangler" \
            --var "ARTFCT_ARTIFACT_TOKEN_SECRET:$ARTFCT_ARTIFACT_TOKEN_SECRET" \
            --var "ARTFCT_ARTIFACT_ORIGIN_SUFFIX:$ARTFCT_ARTIFACT_ORIGIN_SUFFIX" \
            --var "ARTFCT_ARTIFACT_DB_ENABLED:true" \
            --var "ARTFCT_JWT_ISSUER:$ORG_JWT_ISSUER" \
            --var "ARTFCT_JWT_AUDIENCE:$ORG_JWT_AUDIENCE" \
            --var "ARTFCT_JWKS_WRITE_SECRET:$ARTFCT_JWKS_WRITE_SECRET" \
            --var "ARTFCT_REVOCATION_WRITE_SECRET:$ARTFCT_REVOCATION_WRITE_SECRET" \
            --var "ARTFCT_LIMITS_WRITE_SECRET:$ARTFCT_LIMITS_WRITE_SECRET" \
            --var "ARTFCT_GOVERNANCE_SECRET:$ARTFCT_GOVERNANCE_SECRET" \
            --var "ARTFCT_WORKER_EVENT_SECRET:$ARTFCT_WORKER_EVENT_SECRET" \
            --var "ARTFCT_WORKER_EVENT_URL:$ARTFCT_WORKER_EVENT_URL" \
            --var "ARTFCT_APP_ORIGIN:http://127.0.0.1:${LARAVEL_PORT}" \
            --var "ARTFCT_VISITOR_KEY_SECRET:$ARTFCT_VISITOR_KEY_SECRET" \
            --var "ARTFCT_PUBLIC_BASE_URL:http://127.0.0.1:$WORKER_PORT" \
            >"$STATE_DIR/wrangler.log" 2>&1 &
        echo $! > "$STATE_DIR/wrangler.pid"
    )
    until curl -s -o /dev/null "http://127.0.0.1:${WORKER_PORT}/p/x"; do sleep 0.5; done

    echo "==> Publishing the org-JWT signing key to the Worker" >&2
    php artisan auth:publish-jwks

    echo "==> Seeding synthetic orgs ($ORG_A_SLUG, $ORG_B_SLUG)" >&2
    php artisan synthetic:seed --slug="$ORG_A_SLUG" --laravel-only --target=local --quiet-token --no-interaction

    # synthetic:seed's second org is isolation-testing content, not a second
    # admin membership: the OAuth consent flow needs one signed-in user who
    # belongs to *both* orgs (same as the staging live-smoke setup) so a
    # single dev-login session can consent into either by `team` slug.
    php artisan tinker --execute "
        \$admin = App\Models\User::where('email', '${ADMIN_EMAIL}')->firstOrFail();
        \$orgB = App\Models\Team::where('slug', '${ORG_B_SLUG}')->firstOrFail();
        if (! \$admin->belongsToTeam(\$orgB)) {
            \$orgB->memberships()->create(['user_id' => \$admin->id, 'role' => App\Enums\TeamRole::Admin]);
        }
    " >/dev/null

    # RUB-465: permanent creates require a pre-existing Worker org row. Seed is
    # --laravel-only, so push limits (which INSERT OR IGNORE the org) for both.
    echo "==> Provisioning Worker org rows for $ORG_A_SLUG and $ORG_B_SLUG" >&2
    php artisan tinker --execute "
        \$writer = App\Services\Billing\OrgLimitsWriter::default();
        foreach (['${ORG_A_SLUG}', '${ORG_B_SLUG}'] as \$slug) {
            \$team = App\Models\Team::where('slug', \$slug)->firstOrFail();
            if (! \$writer->push(\$team)) {
                throw new RuntimeException('org-limits push failed for ' . \$slug);
            }
        }
    " >/dev/null

    # A long-lived org JWT for the Rust storage/provenance integration
    # tests (backend/tests/storage_integration.rs) — real production-path checks against a
    # live Worker that `cargo test` otherwise silently skips
    # (#[ignore]d) because nothing sets up a Worker + token for them.
    INTEGRATION_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_TOKEN "
        \$team = App\Models\Team::where('slug', '${ORG_A_SLUG}')->firstOrFail();
        \$admin = App\Models\User::where('email', '${ADMIN_EMAIL}')->firstOrFail();
        echo App\Services\Auth\OrgJwtService::default()->mint(\$team, \$admin, App\Enums\TeamRole::Admin, 3600)['token'];
    ")
    echo "ARTFCT_INTEGRATION_TOKEN=$INTEGRATION_TOKEN" >> "$STATE_DIR/env"
    INTEGRATION_READ_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_READ_TOKEN "
        \$team = App\\Models\\Team::where('slug', '${ORG_A_SLUG}')->firstOrFail();
        \$admin = App\\Models\\User::where('email', '${ADMIN_EMAIL}')->firstOrFail();
        echo App\\Services\\Auth\\OrgJwtService::default()->mint(\$team, \$admin, App\\Enums\\TeamRole::Viewer, 3600, ['artifacts:read'])['token'];
    ")
    INTEGRATION_DEPLOY_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_DEPLOY_TOKEN "
        \$team = App\\Models\\Team::where('slug', '${ORG_A_SLUG}')->firstOrFail();
        \$admin = App\\Models\\User::where('email', '${ADMIN_EMAIL}')->firstOrFail();
        echo App\\Services\\Auth\\OrgJwtService::default()->mint(\$team, \$admin, App\\Enums\\TeamRole::Member, 3600, ['artifacts:deploy'])['token'];
    ")
    echo "ARTFCT_INTEGRATION_READ_TOKEN=$INTEGRATION_READ_TOKEN" >> "$STATE_DIR/env"
    echo "ARTFCT_INTEGRATION_DEPLOY_TOKEN=$INTEGRATION_DEPLOY_TOKEN" >> "$STATE_DIR/env"
    # A plain Member of ORG_A, so the sharing tests can have an owner who is
    # not an admin, and a second plain member as the non-owner viewer.
    INTEGRATION_MEMBER_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_MEMBER_TOKEN "
        \$team = App\\Models\\Team::where('slug', '${ORG_A_SLUG}')->firstOrFail();
        \$member = App\\Models\\User::firstOrCreate(
            ['email' => 'e2e-member@example.test'],
            ['name' => 'E2E Member', 'password' => bcrypt('e2e-password')]
        );
        if (! \$member->belongsToTeam(\$team)) {
            \$team->memberships()->create(['user_id' => \$member->id, 'role' => App\\Enums\\TeamRole::Member]);
        }
        echo App\\Services\\Auth\\OrgJwtService::default()->mint(\$team, \$member, App\\Enums\\TeamRole::Member, 3600)['token'];
    ")
    echo "ARTFCT_INTEGRATION_MEMBER_TOKEN=$INTEGRATION_MEMBER_TOKEN" >> "$STATE_DIR/env"
    INTEGRATION_MEMBER2_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_MEMBER2_TOKEN "
        \$team = App\\Models\\Team::where('slug', '${ORG_A_SLUG}')->firstOrFail();
        \$member = App\\Models\\User::firstOrCreate(
            ['email' => 'e2e-member2@example.test'],
            ['name' => 'E2E Member Two', 'password' => bcrypt('e2e-password')]
        );
        if (! \$member->belongsToTeam(\$team)) {
            \$team->memberships()->create(['user_id' => \$member->id, 'role' => App\\Enums\\TeamRole::Member]);
        }
        echo App\\Services\\Auth\\OrgJwtService::default()->mint(\$team, \$member, App\\Enums\\TeamRole::Member, 3600)['token'];
    ")
    echo "ARTFCT_INTEGRATION_MEMBER2_TOKEN=$INTEGRATION_MEMBER2_TOKEN" >> "$STATE_DIR/env"
    # An admin of ORG_B (the admin above already belongs to it), for the
    # cross-org refusals and the public + edit write.
    INTEGRATION_OTHER_ORG_TOKEN=$(mint_org_jwt ARTFCT_INTEGRATION_OTHER_ORG_TOKEN "
        \$team = App\\Models\\Team::where('slug', '${ORG_B_SLUG}')->firstOrFail();
        \$admin = App\\Models\\User::where('email', '${ADMIN_EMAIL}')->firstOrFail();
        echo App\\Services\\Auth\\OrgJwtService::default()->mint(\$team, \$admin, App\\Enums\\TeamRole::Admin, 3600)['token'];
    ")
    echo "ARTFCT_INTEGRATION_OTHER_ORG_TOKEN=$INTEGRATION_OTHER_ORG_TOKEN" >> "$STATE_DIR/env"
    # The app origin an isolated response may be framed by (the Worker gets the
    # same value as ARTFCT_APP_ORIGIN), for the frame-ancestors assertion.
    echo "ARTFCT_INTEGRATION_APP_ORIGIN=http://127.0.0.1:${LARAVEL_PORT}" >> "$STATE_DIR/env"
    echo "ARTFCT_GOVERNANCE_SECRET=$ARTFCT_GOVERNANCE_SECRET" >> "$STATE_DIR/env"
    {
        echo "ARTFCT_INTEGRATION_BASE_URL=http://127.0.0.1:${WORKER_PORT}"
        echo "ARTFCT_INTEGRATION_ORG=${ORG_A_SLUG}"
        echo "ARTFCT_INTEGRATION_PERSIST_TO=${STATE_DIR}/wrangler"
        echo "ARTFCT_WRANGLER_BIN=$(pwd)/${WRANGLER#./}"
    } >> "$STATE_DIR/env"

    echo "==> Starting Laravel (serve + queue worker)" >&2
    # Not `php artisan serve`: its ServeCommand re-execs the actual worker
    # with a filtered environment (only PATH/APP_ENV survive — verified by
    # inspecting the spawned process's env directly), so none of the
    # overrides above would reach it and it would silently fall back to the
    # real .env (sqlite, real WorkOS credentials). PHP's built-in server
    # invoked directly is this script's own child and inherits our exports
    # normally, same as the artisan commands above.
    if [ "${MCP_E2E_OCTANE:-false}" = "true" ]; then
        if [ ! -x ./frankenphp ]; then
            echo "❌ MCP_E2E_OCTANE=true needs ./frankenphp: run php artisan octane:install --server=frankenphp --no-interaction" >&2
            exit 1
        fi
        # Same inheritance reasoning as above, so no `artisan serve`. Octane's
        # own command is this script's child and passes its environment to
        # FrankenPHP; variables_order=EGPCS keeps $_ENV populated for the
        # workers. The admin port is off the default 2019 so a developer's own
        # `composer dev` Octane does not collide with it.
        echo "==> Serving Laravel with Octane (FrankenPHP, 4 workers)" >&2
        php -d variables_order=EGPCS artisan octane:start --server=frankenphp \
            --host=127.0.0.1 --port="${LARAVEL_PORT}" --admin-port="${MCP_E2E_OCTANE_ADMIN_PORT:-2990}" \
            --workers=4 --no-interaction >"$STATE_DIR/laravel.log" 2>&1 &
    else
        php -S "127.0.0.1:${LARAVEL_PORT}" -t public public/index.php >"$STATE_DIR/laravel.log" 2>&1 &
    fi
    echo $! > "$STATE_DIR/laravel.pid"
    # LOG_CHANNEL=stderr for the worker only, so the worker's own log lines
    # (the queue probe's among them) land in queue.log where they can be
    # attributed to the worker process, instead of mixing into the shared
    # storage/logs file that the web process also writes to.
    LOG_CHANNEL=stderr php artisan queue:work --queue=events,indexing,default --tries=1 >"$STATE_DIR/queue.log" 2>&1 &
    echo $! > "$STATE_DIR/queue.pid"
    until curl -s -o /dev/null "http://127.0.0.1:${LARAVEL_PORT}/up"; do sleep 0.5; done

    cat >&2 <<EOF

==> Stack is up.
    Laravel:  http://127.0.0.1:${LARAVEL_PORT}
    Worker:   http://127.0.0.1:${WORKER_PORT}
    Postgres: localhost:55432/artfct_e2e

    Run the MCP live smoke suite against it with:

    MCP_LIVE_BASE_URL=http://127.0.0.1:${LARAVEL_PORT} \\
    MCP_LIVE_EXPECTED_ORG_A=${ORG_A_SLUG} \\
    MCP_LIVE_EXPECTED_ORG_B=${ORG_B_SLUG} \\
    MCP_LIVE_DEV_LOGIN_EMAIL=${ADMIN_EMAIL} \\
    MCP_LIVE_INDEXING_ENABLED="${INDEXING_ENABLED}" node scripts/mcp-live-smoke.mjs

    Run the Rust storage/provenance integration tests against it with:
    scripts/mcp-e2e-stack.sh rust

    Tear down with: scripts/mcp-e2e-stack.sh down
EOF
}

down() {
    echo "==> Stopping Laravel, queue worker, and Worker" >&2
    # Under MCP_E2E_OCTANE the pid is Octane's artisan process, which owns the
    # FrankenPHP server as a child: stop the child first so it is not orphaned.
    # With `php -S` there are no children and this does nothing.
    if [ -f "$STATE_DIR/laravel.pid" ]; then
        pkill -P "$(cat "$STATE_DIR/laravel.pid")" 2>/dev/null || true
    fi
    for pidfile in laravel.pid queue.pid wrangler.pid; do
        if [ -f "$STATE_DIR/$pidfile" ]; then
            kill "$(cat "$STATE_DIR/$pidfile")" 2>/dev/null || true
        fi
    done
    pkill -f "wrangler dev --local --port ${WORKER_PORT}" 2>/dev/null || true

    if [ "${MCP_E2E_EXTERNAL_POSTGRES:-false}" != "true" ]; then
        echo "==> Stopping Postgres" >&2
        $COMPOSE down -v
    fi

    rm -f backend/wrangler.e2e.jsonc
    rm -rf "$STATE_DIR"
    echo "==> Stack torn down." >&2
}

rust() {
    set -a
    # shellcheck disable=SC1090
    . "$STATE_DIR/env"
    set +a
    # --test-threads=1: these tests share one org on one live Worker
    # (unlike unit tests, there's no per-test isolated state), and
    # storage_integration.rs mixes tests that create/delete blobs with
    # export_metadata_round_trips, which exports every artifact currently in
    # the org — run concurrently, a delete from one test can race a
    # concurrently-running export in another and 404. Confirmed by running
    # the failing test alone: passes every time in isolation.
    cargo test -p artfct-backend --locked \
        --test storage_integration \
        -- --ignored --test-threads=1
}

# RUB-365: the console's own redirect, followed to the live Worker. The Pest
# test creates an artifact through the Worker, drives the real
# `ConsoleController::open` route for a real team, and re-issues the URL the
# console emitted -- its host and token unchanged -- against the Worker
# address from the state env, where the isolated `Host` header makes the
# Worker's isolated-origin branch decide.
#
# It inherits the suite's RefreshDatabase, so it migrates the stack's Postgres
# fresh. That is why `run` calls it last, after the smoke and the Rust
# integration tests whose seeded orgs and memberships it would otherwise wipe.
link() {
    set -a
    # shellcheck disable=SC1090
    . "$STATE_DIR/env"
    set +a
    php -d memory_limit=512M vendor/bin/pest tests/Feature/Console/IsolatedOriginLinkTest.php --compact
}

# RUB-435: tenant isolation, end to end. Two real users create two real teams
# and mint credentials through Laravel's own OAuth consent, then every check
# tries to cross from one team into the other against this stack's Laravel and
# Worker. It creates its own uniquely named users and teams, so it neither
# needs nor disturbs the seeded orgs, and it MUST run before `link`, which
# migrates the database fresh.
isolation() {
    ISO_LARAVEL_URL="http://127.0.0.1:${LARAVEL_PORT}" \
        ISO_WORKER_URL="http://127.0.0.1:${WORKER_PORT}" \
        node scripts/tenant-isolation-e2e.mjs
}

# The probe runs on the queue worker, so what it reports is the origin that
# worker would put in a user-facing link. The queue holds its own copy of
# APP_URL, and a drifted copy is invisible from the web service -- staging
# served invitation links on a Railway service domain while every web-facing
# check passed. Assert the copy the worker actually resolves, rather than the
# one a dashboard claims it has.
assert_queue_worker_uses_the_public_origin() {
    local expected="http://127.0.0.1:${LARAVEL_PORT}"
    local marker="origin-check-$$"
    local line

    php artisan tinker --execute "App\Jobs\QueueProbeJob::dispatch('${marker}');" >/dev/null

    for _ in $(seq 1 120); do
        if grep -q "QUEUE_PROBE ${marker}" "$STATE_DIR/queue.log" 2>/dev/null; then
            line=$(grep "QUEUE_PROBE ${marker}" "$STATE_DIR/queue.log" | tail -1)

            if [[ "$line" == *"app_url ${expected}"* ]]; then
                echo "==> Queue worker resolves the public origin (${expected})" >&2
                return 0
            fi

            echo "❌ The queue worker resolved a different origin than the web service:" >&2
            echo "   ${line}" >&2
            return 1
        fi

        sleep 0.5
    done

    echo "❌ The queue probe was never handled; see ${STATE_DIR}/queue.log" >&2
    return 1
}

# The matrix is the gate RUB-363 asked for, so the end-to-end run asserts it
# too, not only the normal suite. It MUST run before up(): up() exports
# DB_CONNECTION=pgsql for the stack's own processes, and PHPUnit's <env>
# entries do not override an already-set environment variable, so a Pest run
# after that point ignores phpunit.xml's sqlite :memory: pinning and
# RefreshDatabase migrates the stack's Postgres fresh -- wiping the seeded orgs
# and memberships the live smoke then needs. Confirmed by getting it wrong: the
# consent page answered 403 because the dev-login user had lost their team.
assert_verification_matrix_is_intact() {
    php -d memory_limit=512M vendor/bin/pest tests/Feature/McpVerificationMatrixTest.php --compact
}

run() {
    trap down EXIT
    assert_verification_matrix_is_intact
    up
    set -a
    # shellcheck disable=SC1090
    . "$STATE_DIR/env"
    set +a
    assert_queue_worker_uses_the_public_origin
    MCP_LIVE_BASE_URL="http://127.0.0.1:${LARAVEL_PORT}" \
        MCP_LIVE_EXPECTED_ORG_A="$ORG_A_SLUG" \
        MCP_LIVE_EXPECTED_ORG_B="$ORG_B_SLUG" \
        MCP_LIVE_DEV_LOGIN_EMAIL="$ADMIN_EMAIL" \
        MCP_LIVE_INDEXING_ENABLED="${INDEXING_ENABLED}" \
        MCP_LIVE_BUNDLE_REGRESSION=1 node scripts/mcp-live-smoke.mjs
    rust
    node scripts/worker-abort-upload.mjs
    link
}

case "${1:-}" in
    up) up ;;
    down) down ;;
    run) run ;;
    rust) rust ;;
    link) link ;;
    isolation) isolation ;;
    *)
        echo "Usage: $0 {up|down|run|rust|link|isolation}" >&2
        exit 1
        ;;
esac
