# Test tools for scripts/self-hosted-local.sh. Not part of a deployment.
ARG WEB_IMAGE=artfct-web:local
ARG RENDERER_IMAGE=artfct-renderer:local

# The app with a throwaway license key. The public key is a constant, so testing
# a license needs a build that trusts another one. Never ship this.
FROM ${WEB_IMAGE} AS web-test
ARG TEST_LICENSE_PUBLIC_KEY
USER root
RUN test -n "$TEST_LICENSE_PUBLIC_KEY" \
    && sed -i "s|PUBLIC_KEY = '[^']*'|PUBLIC_KEY = '$TEST_LICENSE_PUBLIC_KEY'|" app/Services/Billing/EnterpriseLicenseService.php \
    && grep -qF "$TEST_LICENSE_PUBLIC_KEY" app/Services/Billing/EnterpriseLicenseService.php
USER 10001:0

# The isolation and MCP suites: they need artisan and Node.
FROM ${WEB_IMAGE} AS suites
USER root
RUN apk add --no-cache nodejs
USER 10001:0

# Browser journeys: they need Chromium and a way to read the database.
FROM ${RENDERER_IMAGE} AS browser
USER root
RUN apt-get update -qq && apt-get install -y -qq --no-install-recommends curl openssl postgresql-client >/dev/null && rm -rf /var/lib/apt/lists/*
USER 10001:0
