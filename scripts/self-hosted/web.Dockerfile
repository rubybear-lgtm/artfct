# artfct-web: the app, queue worker, scheduler and hosted MCP server in one image.
# Build from the repository root:
#   docker build -f scripts/self-hosted/web.Dockerfile -t artfct-web .
# It is not named Dockerfile at the root because Railway would then build
# hosted Artfct from it instead of Railpack.
ARG PHP_IMAGE=dunglas/frankenphp:1-php8.5-alpine
ARG BUILDPLATFORM

FROM ${PHP_IMAGE} AS base
RUN apk upgrade --no-cache \
    && install-php-extensions pcntl pdo_pgsql zip \
    && setcap -r /usr/local/bin/frankenphp \
    && rm -rf /tmp/*
WORKDIR /app

# PHP packages and browser files are the same on every platform, so they are
# built once, on the machine's own platform.
FROM --platform=${BUILDPLATFORM} ${PHP_IMAGE} AS build
RUN apk add --no-cache nodejs npm git unzip && install-php-extensions pcntl zip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction
COPY package.json package-lock.json ./
RUN npm ci --ignore-scripts --no-audit --no-fund
COPY . .
RUN mkdir -p bootstrap/cache storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize --no-interaction \
    && npm run build \
    && cp vendor/laravel/octane/src/Commands/stubs/frankenphp-worker.php public/frankenphp-worker.php \
    && ln -sfn ../storage/app/public public/storage \
    && rm -rf node_modules tests

FROM base AS web
COPY scripts/self-hosted/php.ini /usr/local/etc/php/conf.d/zz-artfct.ini
COPY scripts/self-hosted/entrypoint.sh /usr/local/bin/artfct
COPY scripts/self-hosted/web.Caddyfile /etc/artfct/web.Caddyfile
COPY --from=build /app /app
# Everything that changes at run time lives in /tmp or in the avatar volume, so
# the root file system can be read-only and any user id works.
RUN mkdir -p storage/app/public && chgrp -R 0 storage/app/public && chmod -R g=u storage/app/public
ENV APP_NAME=Artfct APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr \
    ARTFCT_SELF_HOSTED=true INERTIA_SSR_ENABLED=false \
    APP_CONFIG_CACHE=/tmp/artfct/config.php APP_ROUTES_CACHE=/tmp/artfct/routes.php APP_EVENTS_CACHE=/tmp/artfct/events.php \
    VIEW_COMPILED_PATH=/tmp/artfct/views \
    HOME=/tmp XDG_CONFIG_HOME=/tmp/caddy XDG_DATA_HOME=/tmp/caddy PORT=8080
USER 10001:0
EXPOSE 8080
# The base image checks a port only the web role opens. Compose and Helm check /up.
HEALTHCHECK NONE
ENTRYPOINT ["artfct"]
CMD ["web"]
