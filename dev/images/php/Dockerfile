FROM composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e AS composer
FROM dunglas/frankenphp:1.14.2-php8.6.1-trixie@sha256:34a37bfc4191e800c03000e038e0ecd13e24f54a89596ad0289e504fb2fd5d6c
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && install-php-extensions intl zip \
    && rm -rf /var/lib/apt/lists/*

# Docker copies these directories into new per-worktree cache volumes on first use.
ARG SYMPLE_UID=1000
ARG SYMPLE_GID=1000
RUN install -d -o "$SYMPLE_UID" -g "$SYMPLE_GID" /home/dev /data /data/caddy /config /config/caddy
