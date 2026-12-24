#!/usr/bin/env bash
# Runs the whole self-hosted product on one machine, with throwaway data.
#
#   up            build the images and start everything (add --no-build to reuse them)
#   down          remove the containers, their data and the settings
#   test          sign-in, search, Regulated Mode, license and proxy checks
#   isolation     the tenant isolation and MCP suites
#   parity        the storage suite against both engines: this one, with Postgres 17
#                 and MinIO, and the hosted Cloudflare Worker. `parity-native`
#                 runs the first half only (add --no-build to reuse the images)
#   airgap        `up`, `test` and `isolation` with no route to the internet
#   chart         lints the Helm chart and installs it on a throwaway k3s cluster
#   supply-chain  builds the images, scans them, writes their SBOMs, lints the chart
#
# It needs Docker. `parity` also needs Rust, PHP and Node, and `npm ci` done. It never reads .env.
set -euo pipefail

cd "$(dirname "$0")/.."
export ARTFCT_PROJECT="${ARTFCT_PROJECT:-artfct-self-hosted}"
STATE="$PWD/.self-hosted/$ARTFCT_PROJECT"
COMPOSE_FILES=(-f docker-compose.self-hosted.yml)
IMAGES=(web engine renderer)
TRIVY="aquasec/trivy:0.77.0"

compose() {
    ARTFCT_STATE="$STATE" docker compose --env-file "$STATE/compose.env" "${COMPOSE_FILES[@]}" "$@"
}

free_port() {
    # Docker picks a free port on the host; nothing is left running.
    local id port
    id=$(docker run -d --rm --entrypoint sleep -p 127.0.0.1::80 artfct-web:local 60)
    port=$(docker port "$id" 80/tcp | head -1 | sed 's/.*://')
    docker rm -f "$id" >/dev/null
    echo "$port"
}

# Writes throwaway settings for an HTTPS port and an internet-side port.
settings() {
    docker run --rm --user "$(id -u):0" --entrypoint php \
        -v "$STATE:/state" -v "$PWD/scripts/self-hosted/test/local-settings.php:/local-settings.php:ro" \
        artfct-web:local /local-settings.php /state "$1" "$2"
}

need_stack() {
    [ -f "$STATE/compose.env" ] || { echo "Start it first: scripts/self-hosted-local.sh up" >&2; exit 1; }
}

setting() { sed -n "s/^$2=//p" "$STATE/$1.env"; }

build() {
    echo "==> Building the images"
    docker build -q -f scripts/self-hosted/web.Dockerfile -t artfct-web:local . &
    local web=$!
    docker build -q -f scripts/self-hosted/engine.Dockerfile -t artfct-engine:local . &
    local engine=$!
    docker build -q -t artfct-renderer:local scripts/renderer &
    local renderer=$!
    wait "$web"
    wait "$engine"
    wait "$renderer"
}

up() {
    [ "${1:-}" = --no-build ] || build
    down
    mkdir -p "$STATE"
    settings "$(free_port)" "$(free_port)"

    # A license is checked against a key built into the app, so this stack runs
    # a copy of the image that trusts a throwaway key. Each stack has its own key,
    # so each has its own copy.
    docker build -q -f scripts/self-hosted/test/runner.Dockerfile --target web-test \
        --build-arg TEST_LICENSE_PUBLIC_KEY="$(setting license TEST_LICENSE_PUBLIC_KEY)" -t "artfct-web-test:$ARTFCT_PROJECT" scripts/self-hosted/test >/dev/null
    echo "ARTFCT_WEB_IMAGE=artfct-web-test:$ARTFCT_PROJECT" >>"$STATE/compose.env"

    echo "==> Starting"
    compose up -d --wait --quiet-pull
    echo "Artfct:       $(setting web APP_URL)/setup"
    echo "Setup token:  $(setting web ARTFCT_SETUP_TOKEN)"
    echo "The browser will warn about the certificate, which this stack signs itself."
}

down() {
    [ -f "$STATE/compose.env" ] || return 0
    compose down -v --remove-orphans --timeout 5
    rm -rf "$STATE"
}

build_runners() {
    docker build -q -f scripts/self-hosted/test/runner.Dockerfile --target suites --build-arg "WEB_IMAGE=artfct-web-test:$ARTFCT_PROJECT" -t artfct-runner-suites:local scripts/self-hosted/test >/dev/null
    docker build -q -f scripts/self-hosted/test/runner.Dockerfile --target browser -t artfct-runner-browser:local scripts/self-hosted/test >/dev/null
}

# Runs a container inside a proxy's network, where https://artfct.localhost is
# that proxy, just as it is in a browser on this machine.
run_beside() {
    local proxy=$1
    shift
    # A restarted proxy has a new certificate authority. Docker Desktop can keep
    # showing a container the old content of a file that is overwritten in place.
    rm -f "$STATE/$proxy.crt"
    compose exec -T "$proxy" cat /data/caddy/pki/authorities/local/root.crt >"$STATE/$proxy.crt"
    docker run --rm --network "container:$(compose ps -q "$proxy")" --cap-drop ALL --security-opt no-new-privileges \
        --env-file "$STATE/web.env" -e NODE_EXTRA_CA_CERTS=/ca.crt -e NODE_OPTIONS="--import /localhost.mjs" \
        -v "$STATE/$proxy.crt:/ca.crt:ro" -v "$PWD/scripts/self-hosted/test/localhost.mjs:/localhost.mjs:ro" "$@"
}

journey() {
    local proxy=$1
    shift
    run_beside "$proxy" --security-opt seccomp=scripts/renderer/seccomp.json --shm-size 512m \
        -v "$PWD/scripts/self-hosted/test:/renderer/test:ro" -v "$STATE/journey:/state" \
        artfct-runner-browser:local node "test/$1.mjs" "${@:2}"
}

test_stack() {
    need_stack
    build_runners
    mkdir -p "$STATE/journey"
    chmod 777 "$STATE/journey"

    echo "==> Setup, SSO, SCIM, MCP and indexing without a model"
    journey proxy people
    echo "==> Indexing with an embeddings server and a reranker"
    INDEXING_EMBEDDINGS=openai INDEXING_RERANKER=tei compose up -d --wait web queue
    journey proxy models
    echo "==> Removing a person in the directory"
    journey proxy removal
    echo "==> What an artifact can reach"
    journey proxy containment
    echo "==> Internet side of a split deployment"
    journey dmz dmz
    front_door
    regulated
    licenses
    network
}

front_door() {
    echo "==> Who the front door lets in"
    # 10.98.0.0/15 is 10.98.* and 10.99.*, and only the second may use MCP.
    ARTFCT_ALLOWED_RANGES=10.98.0.0/15 compose up -d --wait proxy
    journey proxy front-door direct
    ARTFCT_ALLOWED_RANGES=10.98.0.0/15 ARTFCT_MCP_RANGES=10.99.0.0/16 ARTFCT_LOAD_BALANCERS=127.0.0.0/8 compose up -d --wait proxy
    journey proxy front-door balanced
    compose up -d --wait proxy
}

regulated() {
    echo "==> Regulated Mode"
    ARTFCT_REGULATED_MODE=true compose up -d --wait web queue scheduler engine
    journey proxy regulated
    compose logs --no-log-prefix --since 10m web engine | node_in_docker "$(cat scripts/self-hosted/test/audit-lines.mjs)"
    compose up -d --wait web queue scheduler engine
}

node_in_docker() {
    docker run --rm -i --network none --entrypoint node artfct-renderer:local --input-type=module -e "$1"
}

with_license() {
    ARTFCT_LICENSE_KEY=$1 compose up -d --wait web
    # The scheduler does this every hour.
    compose exec -T web artfct billing:sync-limits
    journey proxy license "${@:2}"
}

licenses() {
    echo "==> Licenses"
    with_license "$(setting license LICENSE_EXPIRED)" refused "expired more than 30 days ago"
    with_license "$(setting license LICENSE_FORGED)" refused "signature is invalid"
    with_license "$(setting compose ARTFCT_LICENSE_KEY)" accepted
}

network() {
    echo "==> Network limits"
    bash scripts/self-hosted/test/network.sh "$ARTFCT_PROJECT"
}

isolation() {
    need_stack
    build_runners
    local app
    app="$(setting web APP_URL)"
    run_beside proxy -e ISO_LARAVEL_URL="$app" -e ISO_WORKER_URL=http://engine:8080 -e ISO_STATE_ENV=/web.env -e SUITE_PASSWORD="$(openssl rand -hex 12)" \
        -v "$STATE/web.env:/web.env:ro" -v "$PWD/scripts:/app/scripts:ro" --tmpfs /tmp:mode=1777 \
        --entrypoint sh artfct-runner-suites:local /app/scripts/self-hosted/test/suites.sh
}

airgap() {
    # Every network is internal from the start, so nothing can be fetched early.
    export ARTFCT_AIRGAP=true
    up --no-build
    test_stack
    isolation
}

parity() {
    parity_native
    echo "==> Storage suite: the hosted Worker on wrangler dev"
    scripts/mcp-e2e-stack.sh up
    trap 'scripts/mcp-e2e-stack.sh down' EXIT
    scripts/mcp-e2e-stack.sh rust
}

# Its own stack, so it can run next to `up`.
parity_native() (
    ARTFCT_PROJECT=artfct-parity
    export ARTFCT_SUBNET=10.213.78 PARITY_ENGINE_PORT
    [ "${1:-}" = --no-build ] || build
    PARITY_ENGINE_PORT=$(free_port)
    STATE="$PWD/.self-hosted/$ARTFCT_PROJECT"
    COMPOSE_FILES+=(-f scripts/self-hosted/test/parity.compose.yml)
    trap down EXIT
    up --no-build

    curl -sf --retry 10 --retry-delay 1 --retry-all-errors --max-time 20 "http://127.0.0.1:$PARITY_ENGINE_PORT/healthz" >/dev/null || {
        echo "The engine does not answer on port $PARITY_ENGINE_PORT." >&2
        compose ps engine >&2
        compose logs --tail 20 engine >&2
        exit 1
    }

    echo "==> Storage suite: artfct-server with Postgres 17 and MinIO"
    # The seeder refuses production, and the web role has cached that setting.
    compose exec -T -e APP_ENV=local -e APP_CONFIG_CACHE=/tmp/uncached.php web artfct synthetic:seed --slug=zz-mcp-e2e --laravel-only --target=local --quiet-token --no-interaction
    compose exec -T web artfct tinker --execute "$(sed 1d scripts/self-hosted/test/parity-tokens.php)" >"$STATE/tokens.env"
    local postgres minio
    postgres=$(compose port postgres 5432)
    minio=$(compose port minio 9000)
    set -a
    # shellcheck disable=SC1091
    . "$STATE/engine.env"
    # shellcheck disable=SC1091
    . "$STATE/tokens.env"
    set +a
    export ARTFCT_INTEGRATION_ORG=zz-mcp-e2e ARTFCT_INTEGRATION_BASE_URL="http://127.0.0.1:$PARITY_ENGINE_PORT" \
        ARTFCT_INTEGRATION_APP_ORIGIN="$ARTFCT_APP_ORIGIN" ARTFCT_INTEGRATION_STORAGE_URL="$ARTFCT_STORAGE_URL" \
        ARTFCT_INTEGRATION_DATABASE_URL="${ARTFCT_DATABASE_URL/postgres:5432/$postgres}" AWS_ENDPOINT="http://$minio" \
        APP_ENV=local APP_KEY="$(setting web APP_KEY)" DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="${postgres##*:}" DB_DATABASE=artfct DB_USERNAME=artfct DB_PASSWORD="$(setting web DB_PASSWORD)"
    # The suite shares one organization, so its tests take turns.
    cargo test -p artfct-backend --locked --test storage_integration -- --ignored --test-threads=1

    echo "==> Transactions and dropped connections on Postgres 17"
    compose exec -T postgres createdb -U artfct engine_tests
    ARTFCT_TEST_DATABASE_URL="${ARTFCT_INTEGRATION_DATABASE_URL%/*}/engine_tests" \
        cargo test -p artfct-server --locked --test pg_isolation --test client_disconnect -- --ignored --test-threads=1
)

scan() {
    local image out="$PWD/.self-hosted-reports"
    mkdir -p "$out"
    for image in "${IMAGES[@]}"; do
        trivy() { docker run --rm -v /var/run/docker.sock:/var/run/docker.sock -v artfct-trivy-cache:/root/.cache -v "$out:/out" "$TRIVY" "$@"; }
        echo "==> artfct-$image"
        trivy image --quiet --format cyclonedx --output "/out/artfct-$image.cdx.json" "artfct-$image:local"
        # A stripped inventory can give a clean scan of just the base image.
        if [ "$image" = engine ] && ! grep -Fq 'pkg:cargo/tokio@' "$out/artfct-engine.cdx.json"; then
            echo "Engine SBOM is missing the Tokio runtime. Check cargo auditable." >&2
            return 1
        fi
        # Findings without a fix fail too.
        trivy image --quiet --scanners vuln --severity CRITICAL,HIGH --exit-code 1 "artfct-$image:local"
    done
    echo "SBOMs are in .self-hosted-reports/"
}

case "${1:-}" in
    up) up "${2:-}" ;;
    down) down ;;
    test) test_stack ;;
    isolation) isolation ;;
    parity) parity ;;
    parity-native) parity_native "${2:-}" ;;
    airgap) airgap ;;
    build) build ;;
    scan) scan ;;
    logs) need_stack; compose ps --all; compose logs --no-color --tail 80 ;;
    chart) . scripts/self-hosted/test/cluster.sh; chart_test ;;
    supply-chain) . scripts/self-hosted/test/cluster.sh; build; scan; chart_lint ;;
    *) sed -n '2,16s/^# \{0,1\}//p' "$0"; exit 2 ;;
esac
