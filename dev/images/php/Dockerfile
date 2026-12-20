FROM composer:2.11.4@sha256:d301f89c4b4af25be5c735b80cac42e3caaa06c638006b10fa81ab39c4d92646 AS composer
FROM dunglas/frankenphp:1.14.2-php8.5.14-trixie@sha256:b4d48156eddb8f24b56b27f19d046745d2b27c7a576f2d762c31d02937361e93
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && install-php-extensions intl zip \
    && rm -rf /var/lib/apt/lists/*

# Docker copies these directories into new per-worktree cache volumes on first use.
ARG SYMPLE_UID=1000
ARG SYMPLE_GID=1000
RUN install -d -o "$SYMPLE_UID" -g "$SYMPLE_GID" /home/dev /data /data/caddy /config /config/caddy
