ARG MAGO_RELEASE=ghcr.io/carthage-software/mago:1.61.0@sha256:3f35d3d63c99524dd31eec676b5c7b0164e5815cb21bae014d9d50b9da9446b1
FROM ${MAGO_RELEASE} AS release

# Provide the PHP runtime and extensions used by project-configured analyzer workers.
FROM php:8.6.0-cli-trixie@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install -j4 intl zip \
    && apt-get purge -y libicu-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/*
ARG MAGO_RELEASE
COPY --from=release /usr/local/bin/mago /usr/local/bin/mago
ADD --chmod=0644 --checksum=sha256:0562f9f7aa4ee4f7d5e35460d447bd8c4594b7d73c535bffb3ab88c027af771d https://raw.githubusercontent.com/carthage-software/mago/08934a6e3925cc1c836041efc931505330911f6e/LICENSE-MIT /usr/share/licenses/mago/LICENSE-MIT
ADD --chmod=0644 --checksum=sha256:62c7a1e35f56406896d7aa7ca52d0cc0d272ac022b5d2796e7d6905db8a3636a https://raw.githubusercontent.com/carthage-software/mago/08934a6e3925cc1c836041efc931505330911f6e/LICENSE-APACHE /usr/share/licenses/mago/LICENSE-APACHE
LABEL io.xormania.symfony-dev.mago.release-image="${MAGO_RELEASE}"
RUN chmod 755 /usr/share/licenses /usr/share/licenses/mago && test "$(mago --version)" = "mago 1.61.0"
ENTRYPOINT []
