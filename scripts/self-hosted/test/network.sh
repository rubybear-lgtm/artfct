#!/usr/bin/env bash
# What each container can reach. A probe that finds nothing proves something only
# if the same probe finds something elsewhere, so each has a working counterpart.
set -euo pipefail

project=$1
failed=0

probe() {
    local network=$1 url=$2
    docker run --rm --network "$network" --cap-drop ALL artfct-runner-browser:local \
        curl -sk -o /dev/null --connect-timeout 3 --max-time 6 "$url" >/dev/null 2>&1 && echo reached || echo blocked
}

expect() {
    local name=$1 wanted=$2 got=$3
    if [ "$got" = "$wanted" ]; then echo "ok   $name"; else echo "FAIL $name (got $got)"; failed=1; fi
}

inside() { echo "container:$(docker ps -q --filter "label=com.docker.compose.project=$project" --filter "label=com.docker.compose.service=$1")"; }

expect "the probe reaches the internet from an ordinary network" reached "$(probe bridge https://1.1.1.1/)"

services=(web queue scheduler engine renderer postgres minio polis)
[ "${ARTFCT_AIRGAP:-false}" = true ] && services+=(proxy dmz)
for service in "${services[@]}"; do
    expect "$service cannot reach the internet" blocked "$(probe "$(inside "$service")" https://1.1.1.1/)"
done

expect "the renderer reaches the engine" reached "$(probe "$(inside renderer)" http://engine:8080/healthz)"
for target in http://web:8080/up http://minio:9000/ http://polis:5225/api/health telnet://postgres:5432; do
    expect "the renderer cannot reach $target" blocked "$(probe "$(inside renderer)" "$target")"
done
expect "the app reaches Polis" reached "$(probe "$(inside web)" http://polis:5225/api/health)"

exit "$failed"
