# Chromium sidecar for self-hosted indexing. Run it on an internal network only:
# it needs the engine and nothing else.
FROM node:24-trixie-slim AS node

FROM ubuntu:24.04
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /tmp/node_modules

WORKDIR /renderer
COPY package.json package-lock.json ./
ENV PLAYWRIGHT_BROWSERS_PATH=/browsers
# Only headless Chromium is installed, and npm does not stay in the image.
RUN apt-get update -qq && apt-get upgrade -y -qq \
    && node /tmp/node_modules/npm/bin/npm-cli.js ci --omit=dev --ignore-scripts --no-audit --no-fund \
    && node node_modules/playwright-core/cli.js install --with-deps --only-shell chromium \
    && rm -rf /tmp/* /root/.npm /var/lib/apt/lists/*
COPY server.mjs ./

USER 10001:0
ENV NODE_ENV=production PORT=3000 HOME=/tmp
EXPOSE 3000
HEALTHCHECK --interval=30s --timeout=5s --retries=3 \
    CMD node -e "fetch('http://127.0.0.1:'+process.env.PORT+'/health').then(r=>process.exit(r.ok?0:1),()=>process.exit(1))"
CMD ["node", "server.mjs"]
