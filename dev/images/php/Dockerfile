FROM composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer
FROM dunglas/frankenphp:1.14.0-php8.5.13-trixie@sha256:b8e0919047838ea32771ef573d74df9a9128de1e908a999366e26c11bc6e7ba4
COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && install-php-extensions intl zip \
    && rm -rf /var/lib/apt/lists/*

# Docker copies these directories into new per-worktree cache volumes on first use.
ARG SYMFONY_DEV_UID=1000
ARG SYMFONY_DEV_GID=1000
RUN install -d -o "$SYMFONY_DEV_UID" -g "$SYMFONY_DEV_GID" /home/dev /data /data/caddy /config /config/caddy
