# syntax=docker/dockerfile:1.7
ARG RUST_IMAGE=rust:1.100.0-bookworm@sha256:75d26c23c24cc6ea1cdabf0714a6bff8fd7bf3248716043fd7ae86dac7f41b94
ARG PHP_IMAGE=php:8.6.0-cli-trixie@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13
ARG PYTHON_IMAGE=python:3.12.16-slim-trixie@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016
ARG UV_IMAGE=ghcr.io/astral-sh/uv:0.13.10@sha256:a3ea1357342c1a4bf9a0c53a3deb1b55379aefa037338d8113d5771efa01774f
ARG COMPOSER_IMAGE=composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365

FROM ${RUST_IMAGE} AS poc-source
WORKDIR /poc
RUN --mount=type=secret,id=proxy_ca <<'SH'
set -eu
revision=4e811e48ee9c934791695ebfc9622daa251534b4
if [ -s /run/secrets/proxy_ca ]; then export GIT_SSL_CAINFO=/run/secrets/proxy_ca; fi
git init -q .
git remote add origin https://github.com/xormania/mago-serena_v2-poc.git
git fetch --no-tags --depth=1 origin "$revision"
git checkout --detach FETCH_HEAD
test "$(git rev-parse HEAD)" = "$revision"
printf '%s\n' "$revision" > /poc-source.sha
SH

FROM ${RUST_IMAGE} AS mago

ARG MAGO_BUILD_JOBS=4
WORKDIR /src
COPY --from=poc-source /poc/patches/mago-lsp-extensions.patch /patches/
COPY mago-language-server-cargo.patch /patches/

# Apply the experimental server to the exact stable release. The Cargo patch,
# made for this release, adds the server's dependencies to its manifest and lock
# while keeping every version the release locks.
RUN --mount=type=secret,id=proxy_ca <<'SH'
set -eu
mago=08934a6e3925cc1c836041efc931505330911f6e
lsp=53f32a871e5c226af855dc5579a48dba6bb13cbb
base=40f23211f1dd5714b6cd878b9752903f7cfd154d
if [ -s /run/secrets/proxy_ca ]; then export GIT_SSL_CAINFO=/run/secrets/proxy_ca; fi
git init -q .
git remote add origin https://github.com/carthage-software/mago.git
git fetch --no-tags --depth=1 origin "$mago" "$lsp" "$base"
git checkout --detach "$mago"
git diff --binary "$base" "$lsp" -- . ':!Cargo.toml' ':!Cargo.lock' > /patches/mago-language-server.patch
git apply /patches/mago-language-server.patch
git apply /patches/mago-language-server-cargo.patch
git apply /patches/mago-lsp-extensions.patch
printf '%s  %s\n' 6c2286f1a6c3d5062ca0021860936237cdb8936a980bbdf522d6d029fb5db117 Cargo.lock | sha256sum -c -
mkdir /output
printf '%s\n' "$mago" > /output/mago-source.sha
printf '%s\n' "$lsp" > /output/mago-lsp-source.sha
printf '%s\n' "$base" > /output/mago-lsp-base.sha
SH

RUN --mount=type=cache,target=/usr/local/cargo/registry \
    --mount=type=cache,target=/src/target \
    --mount=type=secret,id=proxy_ca <<'SH'
set -eu
if [ -s /run/secrets/proxy_ca ]; then export CARGO_HTTP_CAINFO=/run/secrets/proxy_ca; fi
cargo build --locked --release -p mago --bin mago -j "$MAGO_BUILD_JOBS"
install -m755 target/release/mago /output/mago
test "$(/output/mago --version)" = 'mago 1.61.0'
rustc --version > /output/rust-version.txt
mkdir -p /licenses/mago /licenses/cargo
cp LICENSE-APACHE LICENSE-MIT crates/prelude/assets/extensions/rdkafka.NOTICE Cargo.lock /licenses/mago/
find /usr/local/cargo/registry/src -type f \( -iname 'LICENSE*' -o -iname 'NOTICE*' -o -iname 'COPYING*' \) \
    -exec cp --parents '{}' /licenses/cargo/ \;
SH

FROM ${PYTHON_IMAGE} AS python
FROM ${UV_IMAGE} AS uv
FROM ${COMPOSER_IMAGE} AS composer
FROM ${PHP_IMAGE}

ARG PHP_IMAGE
ARG PYTHON_IMAGE
ARG UV_IMAGE
ARG COMPOSER_IMAGE
ARG RUST_IMAGE
ARG TARGETARCH
ARG SYMFONY_LSP_VERSION=0.24.2

# Install the PHP 8.6 extensions and Python/Composer runtime libraries from
# the signed Trixie package snapshot, with PHP modules built from PHP's source.
RUN <<'SH'
set -eu
snapshot=20261127T084540Z
sed -i \
    -e "s|^URIs: http://deb.debian.org/|URIs: https://snapshot.debian.org/archive/|" \
    -e "/^URIs:/s|$|/$snapshot/|" \
    -e '/^Suites:/i Check-Valid-Until: no' \
    /etc/apt/sources.list.d/debian.sources
apt-get update
apt-get install -y --no-install-recommends \
    git unzip libexpat1 libgdbm6t64 libicu76 libzip5 libicu-dev libzip-dev
docker-php-ext-install -j4 intl zip
apt-get purge -y --auto-remove libicu-dev libzip-dev
rm -rf /var/lib/apt/lists/*
printf '%s\n' "$snapshot" > /opt/debian-snapshot.txt
SH
COPY --from=python /usr/local/ /usr/local/
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=mago /output/mago /usr/local/bin/mago
COPY --from=mago /output/*.sha /output/rust-version.txt /opt/mago-serena-provider/
COPY --from=mago /licenses/ /opt/mago-serena-provider/licenses/
COPY --from=mago /patches/ /opt/mago-serena-provider/patches/
COPY --from=poc-source /poc-source.sha /opt/mago-serena-provider/
COPY --from=poc-source /poc/LICENSE /opt/mago-serena-provider/licenses/poc/LICENSE
RUN install -d -m0755 /opt/mago-serena-provider/licenses/composer /opt/mago-serena-provider/licenses/symfony-lsp
ADD --checksum=sha256:7855ac293067aebe7e51afdd23b9dea54b8be24187dbecc9b9142581c37f596c --chmod=0644 https://raw.githubusercontent.com/composer/composer/e4a580d4d41edb0eb5a470f441c9780ba49df75f/LICENSE /opt/mago-serena-provider/licenses/composer/LICENSE
RUN --mount=type=secret,id=proxy_ca <<'SH'
set -eu
if [ -s /run/secrets/proxy_ca ]; then export SSL_CERT_FILE=/run/secrets/proxy_ca CURL_CA_BUNDLE=/run/secrets/proxy_ca; fi
case "${TARGETARCH:-amd64}" in
    amd64)
        sf_arch=linux-x64
        sf_sha=d7e39420ad9058fb1edeaf13f0846c5e7c351467b90702336c12b8ce13f8a09f
        ;;
    arm64)
        sf_arch=linux-arm64
        sf_sha=61ab69f7dbfe2a3216584fdde9e2247e56085461796f96fa1e14711dcb729400
        ;;
    *)
        echo "Unsupported TARGETARCH for symfony-lsp: ${TARGETARCH}" >&2
        exit 1
        ;;
esac
sf_dir="symfony-lsp-v${SYMFONY_LSP_VERSION}-${sf_arch}"
sf_url="https://github.com/symfony/language-tools/releases/download/v${SYMFONY_LSP_VERSION}/${sf_dir}.tar.gz"
curl -fsSL "$sf_url" -o /tmp/symfony-lsp.tar.gz
printf '%s  %s\n' "$sf_sha" /tmp/symfony-lsp.tar.gz | sha256sum -c -
tar -xzf /tmp/symfony-lsp.tar.gz -C /tmp
install -m755 "/tmp/${sf_dir}/symfony-lsp" /usr/local/bin/symfony-lsp
cp "/tmp/${sf_dir}/LICENSE" "/tmp/${sf_dir}/THIRD_PARTY_NOTICES.md" /opt/mago-serena-provider/licenses/symfony-lsp/
cp -R "/tmp/${sf_dir}/THIRD_PARTY_LICENSES" /opt/mago-serena-provider/licenses/symfony-lsp/
test "$(/usr/local/bin/symfony-lsp --version)" = "Symfony Language Tools ${SYMFONY_LSP_VERSION}"
rm -rf /tmp/symfony-lsp.tar.gz "/tmp/${sf_dir}"
SH

ENV UV_PROJECT_ENVIRONMENT=/opt/venv UV_PYTHON_DOWNLOADS=never
COPY --from=poc-source /poc/adapter /opt/adapter
WORKDIR /opt/provider
COPY pyproject.toml uv.lock identity.py ./
COPY domain ./domain
COPY backend ./backend
RUN --mount=type=bind,from=uv,source=/uv,target=/usr/local/bin/uv \
    --mount=type=secret,id=proxy_ca \
    --mount=type=cache,target=/root/.cache/uv <<'SH'
set -eu
if [ -s /run/secrets/proxy_ca ]; then export SSL_CERT_FILE=/run/secrets/proxy_ca GIT_SSL_CAINFO=/run/secrets/proxy_ca; fi
ldconfig
uv sync --locked --no-dev --no-editable --python /usr/local/bin/python3
/opt/venv/bin/python identity.py "$PHP_IMAGE" "$PYTHON_IMAGE" "$UV_IMAGE" "$COMPOSER_IMAGE" "$RUST_IMAGE" "$(uv --version)"
ln -s mago /usr/local/bin/mago-native
# Use the PoC adapter's manifest path so its pre-launch binary check stays active.
ln -s /opt/mago-serena-provider/identity.json /opt/toolchain-runtime.json
install -d -m1777 /state
SH

# Keep the package-relative paths used by the standalone verifier and the public launcher entry point.
COPY --from=preparation . /opt/provider/src/Preparation/
COPY start.py verify-preparation.php /opt/provider/resources/mago/serena/
RUN ln -s resources/mago/serena/start.py /opt/provider/start.py

ENV PATH=/opt/venv/bin:$PATH HOME=/state SERENA_HOME=/state/serena \
    MAGO_EXPERIMENTAL_SERVER=1 PYTHONUNBUFFERED=1
WORKDIR /workspace
USER 1000:1000
CMD ["mago", "--version"]
