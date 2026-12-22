ARG MAGO_RELEASE=ghcr.io/carthage-software/mago:1.68.0@sha256:8c8d95326cba3ac42a328c3015795e84fcd08d7cc52b16932e2e6020f2eba97a
FROM ${MAGO_RELEASE} AS release

# Provide the PHP runtime and extensions used by project-configured analyzer workers.
FROM php:8.6.1-cli-trixie@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50
RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libzip-dev \
    && docker-php-ext-install -j4 intl zip \
    && apt-get purge -y libicu-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/*
ARG MAGO_RELEASE
COPY --from=release /usr/local/bin/mago /usr/local/bin/mago
ADD --chmod=0644 --checksum=sha256:0562f9f7aa4ee4f7d5e35460d447bd8c4594b7d73c535bffb3ab88c027af771d https://raw.githubusercontent.com/carthage-software/mago/5b3c41f0df77fbcdfed0e852e73cf005ddb2d79c/LICENSE-MIT /usr/share/licenses/mago/LICENSE-MIT
ADD --chmod=0644 --checksum=sha256:62c7a1e35f56406896d7aa7ca52d0cc0d272ac022b5d2796e7d6905db8a3636a https://raw.githubusercontent.com/carthage-software/mago/5b3c41f0df77fbcdfed0e852e73cf005ddb2d79c/LICENSE-APACHE /usr/share/licenses/mago/LICENSE-APACHE
LABEL io.minspec.symple.mago.release-image="${MAGO_RELEASE}"
RUN chmod 755 /usr/share/licenses /usr/share/licenses/mago && test "$(mago --version)" = "mago 1.68.0"
ENTRYPOINT []
