# Installs the chart on a throwaway k3s cluster in Docker. Sourced by
# scripts/self-hosted-local.sh. Needs helm and node on this machine.
# shellcheck shell=bash
K3S_IMAGE=rancher/k3s:v1.35.0-k3s1
K3S=artfct-k3s
MINIO_IMAGE=$(sed -n 's/^ *image: \(cgr.dev.*\)$/\1/p' docker-compose.self-hosted.yml)

# Helm reports the two Caddyfile links on every run.
helm() { command helm "$@" 2> >(grep -v 'found symbolic link' >&2); }

kube() { docker exec -i "$K3S" kubectl "$@"; }

cluster_down() { docker rm -fv "$K3S" >/dev/null 2>&1 || true; }

cluster_up() {
    cluster_down
    # k3s loads every archive in this folder when it starts.
    mkdir -p "$STATE/images"
    local image
    local tagged_images=(boxyhq/jackson:26.2.0 pgvector/pgvector:pg17)
    for image in "${tagged_images[@]}" "$MINIO_IMAGE"; do
        docker image inspect "$image" >/dev/null 2>&1 || docker pull -q "$image"
    done
    docker tag "$MINIO_IMAGE" artfct-test/minio:local
    docker save -o "$STATE/images/artfct.tar" artfct-web:local artfct-engine:local artfct-renderer:local \
        "${tagged_images[@]}" artfct-test/minio:local
    docker run -d --privileged --name "$K3S" -p 127.0.0.1::6443 --tmpfs /run --tmpfs /var/run \
        -v "$STATE/images:/var/lib/rancher/k3s/agent/images:ro" "$K3S_IMAGE" server --disable traefik --disable metrics-server --disable servicelb >/dev/null
    local attempt
    for attempt in $(seq 1 180); do
        kube get --raw /readyz >/dev/null 2>&1 && break
        [ "$attempt" -lt 180 ] || { docker logs --tail 20 "$K3S" >&2; return 1; }
        sleep 1
    done
    docker exec "$K3S" mkdir -p /var/lib/kubelet/seccomp/artfct
    docker exec -i "$K3S" tee /var/lib/kubelet/seccomp/artfct/renderer.json <charts/artfct/files/renderer-seccomp.json >/dev/null
    docker exec "$K3S" cat /etc/rancher/k3s/k3s.yaml | sed "s|127.0.0.1:6443|$(docker port "$K3S" 6443/tcp | head -1)|" >"$STATE/kubeconfig"
    chmod 600 "$STATE/kubeconfig"
}

secret() { kube create secret generic "$2" -n "$1" --from-env-file=/dev/stdin; }

cluster_settings() {
    settings 443 8443
    # In the chart these come from values, or point somewhere else.
    local shared='^(ARTFCT_ARTIFACT_TOKEN_SECRET|ARTFCT_JWKS_WRITE_SECRET|ARTFCT_REVOCATION_WRITE_SECRET|ARTFCT_LIMITS_WRITE_SECRET|ARTFCT_GOVERNANCE_SECRET|ARTFCT_WORKER_EVENT_SECRET)='
    kube create namespace artfct
    # The renderer, app and engine must all pass the strictest built-in policy.
    kube label namespace artfct pod-security.kubernetes.io/enforce=restricted >/dev/null
    grep -E "$shared" "$STATE/web.env" | secret artfct artfct-shared
    grep -E '^(APP_KEY|DB_PASSWORD|ARTFCT_SETUP_TOKEN|ORG_JWT_KID|ORG_JWT_PRIVATE_KEY_B64|ARTFCT_VISITOR_KEY_SECRET|MAIL_MAILER|POLIS_API_KEY|POLIS_CLIENT_SECRET_VERIFIER|POLIS_WEBHOOK_SECRET)=' "$STATE/web.env" | secret artfct artfct-app
    grep -E '^(ARTFCT_DATABASE_URL|ARTFCT_VISITOR_KEY_SECRET|AWS_[A-Z_]+)=' "$STATE/engine.env" | sed 's|@postgres:|@postgres.stores:|; s|//minio:|//minio.stores:|' | secret artfct artfct-engine
    grep -Ev '^(HOSTNAME|DB_ENGINE|DB_TYPE|EXTERNAL_URL|NEXTAUTH_URL|DO_NOT_TRACK)=' "$STATE/polis.env" | sed 's|@postgres:|@postgres.stores:|' | secret artfct artfct-polis

    kube create namespace stores --dry-run=client -o yaml | kube apply -f - >/dev/null
    printf 'POSTGRES_USER=artfct\nPOSTGRES_DB=artfct\nPOSTGRES_PASSWORD=%s\nMINIO_ROOT_USER=artfct\nMINIO_ROOT_PASSWORD=%s\n' \
        "$(setting compose ARTFCT_DB_PASSWORD)" "$(setting compose ARTFCT_S3_SECRET)" | secret stores stores
    kube create configmap polis-database -n stores --from-file=polis.sql=/dev/stdin <scripts/self-hosted/polis-database.sql

    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=artfct.localhost \
        -addext 'subjectAltName=DNS:artfct.localhost,DNS:polis.localhost,DNS:*.artfct-sandbox.localhost' \
        -keyout "$STATE/tls.key" -out "$STATE/tls.crt" 2>/dev/null
    docker cp "$STATE/tls.key" "$K3S:/tls.key"
    docker cp "$STATE/tls.crt" "$K3S:/tls.crt"
    kube create secret tls artfct-tls -n artfct --cert=/tls.crt --key=/tls.key
}

install_chart() {
    helm upgrade --install artfct charts/artfct --kubeconfig "$STATE/kubeconfig" -n artfct \
        -f scripts/self-hosted/test/cluster-values.yaml "$@" --wait --wait-for-jobs --timeout 5m >/dev/null
}

chart_refuses() {
    local name=$1 answer
    shift
    answer=$(command helm template artfct charts/artfct "$@" 2>&1 >/dev/null) || true
    case "$answer" in
        *"Set proxy.trustedProxies"*) echo "ok   $name is refused" ;;
        *) echo "FAIL $name is refused"; return 1 ;;
    esac
}

chart_lint() {
    echo "==> Helm lint and template"
    node scripts/self-hosted/kubernetes-seccomp.mjs --check
    local values
    for values in charts/artfct/examples/*.yaml scripts/self-hosted/test/cluster-values.yaml; do
        helm lint --quiet charts/artfct -f "$values"
        helm template artfct charts/artfct -f "$values" >/dev/null
        echo "ok   $values"
    done

    echo "==> Settings that would let everyone in"
    local base=charts/artfct/examples/on-prem.yaml
    chart_refuses "an Ingress that hides the caller" -f "$base" --set ingress.enabled=true,proxy.service.type=ClusterIP
    chart_refuses "a load balancer that hides the caller" -f "$base" --set proxy.service.externalTrafficPolicy=Cluster
    chart_refuses "MCP ranges behind such an Ingress" -f "$base" --set ingress.enabled=true,proxy.mcpRanges=10.0.0.0/8 --set-string 'proxy.allowedRanges=0.0.0.0/0 ::/0'
    helm template artfct charts/artfct -f "$base" --set ingress.enabled=true,proxy.service.type=ClusterIP,proxy.trustedProxies=10.1.0.0/16 >/dev/null
    echo "ok   an Ingress whose range is trusted is accepted"
}

cluster_check() {
    local name=$1 wanted=$2 got
    shift 2
    got=$("$@" 2>/dev/null) || got=failed
    if [ "$got" = "$wanted" ]; then echo "ok   $name"; else echo "FAIL $name (got $got)"; CLUSTER_FAILED=1; fi
}

cluster_network() {
    local connect='const [h,p]=process.argv[1].split(":");const s=require("net").connect({host:h,port:p,timeout:4000});const end=(r)=>{console.log(r);process.exit()};s.on("connect",()=>end("reached"));s.on("error",()=>end("blocked"));s.on("timeout",()=>end("blocked"))'
    ip() { kube get service "$2" -n "$1" -o 'jsonpath={.spec.clusterIP}'; }
    echo "==> Network limits on the cluster"
    kube run probe -n stores --image=artfct-renderer:local --image-pull-policy=Never --restart=Never --command -- sleep 600 >/dev/null
    kube wait -n stores --for=condition=Ready pod/probe --timeout=60s >/dev/null
    cluster_check "a pod with no policy reaches the internet" reached kube exec -n stores probe -- node -e "$connect" 1.1.1.1:443
    cluster_check "the renderer cannot reach the internet" blocked kube exec -n artfct deploy/artfct-renderer -- node -e "$connect" 1.1.1.1:443
    cluster_check "the renderer cannot reach the database" blocked kube exec -n artfct deploy/artfct-renderer -- node -e "$connect" "$(ip stores postgres):5432"
    cluster_check "the renderer cannot reach the app" blocked kube exec -n artfct deploy/artfct-renderer -- node -e "$connect" "$(ip artfct artfct-web):8080"
    cluster_check "the renderer reaches the engine" reached kube exec -n artfct deploy/artfct-renderer -- node -e "$connect" "$(ip artfct artfct-engine):8080"
    cluster_check "another namespace cannot reach the engine directly" blocked kube exec -n stores probe -- node -e "$connect" "$(ip artfct artfct-engine):8080"
    cluster_check "another namespace reaches the front door" reached kube exec -n stores probe -- node -e "$connect" "$(ip artfct artfct-proxy):443"
    # shellcheck disable=SC2016
    local get='process.env.NODE_TLS_REJECT_UNAUTHORIZED=0;const [h,path]=process.argv.slice(1);require("https").get({host:h,path,servername:"artfct.localhost",headers:{host:"artfct.localhost"}},(r)=>{console.log(r.statusCode);process.exit()})'
    cluster_check "the front door serves the sign-in page" 200 kube exec -n stores probe -- node -e "$get" "$(ip artfct artfct-proxy)" /login
    cluster_check "the internet side refuses it" 404 kube exec -n stores probe -- node -e "$get" "$(ip artfct artfct-dmz)" /login
    cluster_check "internal routes are refused at the front door" 404 kube exec -n stores probe -- node -e "$get" "$(ip artfct artfct-proxy)" /v1/internal/org-settings
}

chart_test() (
    ARTFCT_PROJECT=artfct-cluster
    STATE="$PWD/.self-hosted/$ARTFCT_PROJECT"
    CLUSTER_FAILED=0
    chart_lint
    rm -rf "$STATE"
    mkdir -p "$STATE/journey"
    chmod 777 "$STATE/journey"
    [ -n "${ARTFCT_KEEP_CLUSTER:-}" ] || trap 'cluster_down; rm -rf "$STATE"' EXIT
    docker build -q -f scripts/self-hosted/test/runner.Dockerfile --target browser -t artfct-runner-browser:local scripts/self-hosted/test >/dev/null

    echo "==> Installing the chart on Kubernetes"
    cluster_up
    cluster_settings
    kube apply -f - <scripts/self-hosted/test/cluster-stores.yaml >/dev/null
    kube rollout status -n stores deploy/postgres deploy/minio --timeout=120s >/dev/null
    install_chart || { kube get pods -n artfct; kube get events -n artfct --sort-by=.lastTimestamp | tail -15; exit 1; }
    kube wait -n artfct --for=condition=complete job/artfct-setup-1 --timeout=0s >/dev/null
    echo "ok   every workload is ready, as user id $(kube exec -n artfct deploy/artfct-web -c web -- id -u)"

    docker exec -d "$K3S" kubectl port-forward -n artfct service/artfct-proxy 443:443
    docker exec -d "$K3S" kubectl port-forward -n stores service/postgres 5432:5432
    sleep 3
    docker run --rm --network "container:$K3S" --cap-drop ALL --security-opt no-new-privileges \
        --security-opt seccomp=scripts/renderer/seccomp.json --shm-size 512m --env-file "$STATE/web.env" \
        -e APP_URL=https://artfct.localhost -e ARTFCT_ARTIFACT_ORIGIN_SUFFIX=.artfct-sandbox.localhost -e DB_HOST=127.0.0.1 \
        -e NODE_EXTRA_CA_CERTS=/ca.crt -e NODE_OPTIONS="--import /localhost.mjs" -v "$STATE/tls.crt:/ca.crt:ro" \
        -v "$PWD/scripts/self-hosted/test/localhost.mjs:/localhost.mjs:ro" -v "$PWD/scripts/self-hosted/test:/renderer/test:ro" \
        -v "$STATE/journey:/state" artfct-runner-browser:local node test/cluster.mjs
    cluster_network
    cluster_check "artifact data is off by default" false kube exec -n artfct deploy/artfct-web -c web -- printenv ARTFCT_ARTIFACT_DB_ENABLED

    echo "==> Upgrading the release"
    install_chart --set regulatedMode=true,artifactData=true,queue.replicas=0
    kube wait -n artfct --for=condition=complete job/artfct-setup-2 --timeout=0s >/dev/null
    cluster_check "the upgrade suspends queue workers" 0 kube get -n artfct deploy/artfct-queue -o 'jsonpath={.spec.replicas}'
    cluster_check "the upgrade reaches the engine" true kube exec -n artfct deploy/artfct-web -c web -- printenv ARTFCT_REGULATED_MODE
    cluster_check "the upgrade turns on artifact data in the app" true kube exec -n artfct deploy/artfct-web -c web -- printenv ARTFCT_ARTIFACT_DB_ENABLED
    cluster_check "and in the engine" true kube get -n artfct deploy/artfct-engine -o 'jsonpath={.spec.template.spec.containers[0].env[?(@.name=="ARTFCT_ARTIFACT_DB_ENABLED")].value}'
    exit "$CLUSTER_FAILED"
)
