#!/bin/sh
# One image, several roles: web, queue, scheduler, setup, wait-for-setup, or any artisan command.
set -eu

cd /app
mkdir -p /tmp/artfct/views

case "${1:-web}" in
    web)
        php artisan optimize --except=views --no-interaction
        export LARAVEL_OCTANE=1 APP_BASE_PATH=/app APP_PUBLIC_PATH=/app/public MAX_REQUESTS="${OCTANE_MAX_REQUESTS:-500}" REQUEST_MAX_EXECUTION_TIME=30
        exec frankenphp run --config /etc/artfct/web.Caddyfile --adapter caddyfile
        ;;
    queue)
        php artisan config:cache --no-interaction
        exec php artisan queue:work --queue=events,indexing,default --tries=1 --max-time=3600 --no-interaction
        ;;
    scheduler)
        php artisan config:cache --no-interaction
        exec php artisan schedule:work --no-interaction
        ;;
    setup)
        # Safe to repeat: run it on every install and upgrade.
        php artisan migrate --force --no-interaction
        for attempt in $(seq 1 60); do
            if php artisan auth:publish-jwks --no-interaction; then exit 0; fi
            echo "The engine is not ready for the signing keys (attempt $attempt)." >&2
            sleep 2
        done
        exit 1
        ;;
    wait-for-setup)
        # Exits 0 once every migration has run.
        until php artisan migrate:status --pending=1 --no-interaction >/dev/null 2>&1; do sleep 2; done
        ;;
    *)
        exec php artisan "$@"
        ;;
esac
