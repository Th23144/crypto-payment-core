# Local no-funds regression image (outside GitHub hosted runners).
# Build needs internet once to pull official base images/packages.
# Test container itself has Docker network_mode: none.
ARG PHP_VERSION=8.3
FROM node:22-bookworm-slim AS node

ARG PHP_VERSION
FROM php:${PHP_VERSION}-cli-bookworm

RUN apt-get update \
    && apt-get install -y --no-install-recommends \
         git python3 zip unzip curl ca-certificates \
         libsqlite3-dev libzip-dev libonig-dev \
    && docker-php-ext-install -j2 pdo_sqlite pdo_mysql mysqli mbstring zip \
    && rm -rf /var/lib/apt/lists/*

# Node 22 is needed by the repo's offline checkout/QR smoke checks.
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY entrypoint.sh /usr/local/bin/cpc-local-validation.sh
RUN chmod 0755 /usr/local/bin/cpc-local-validation.sh

WORKDIR /work
ENTRYPOINT ["bash", "/usr/local/bin/cpc-local-validation.sh"]
