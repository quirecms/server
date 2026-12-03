#syntax=docker/dockerfile:1

# The agent: PHP for its code, the Docker CLI with Compose and Buildx (it acts through the Docker gate,
# never on the socket itself), Composer (to get the skeleton of new sites and work out updates, without
# running any package's code), Git with SSH (Git mode sites' repositories), cosign with curl and tar
# (the updater checks and unpacks a new release of the server), and restic (backups off the server).
#
# Images are pinned by digest (a tag can be moved, a digest can't); Dependabot proposes new ones.
FROM docker:29.10.1-cli@sha256:4e60c31615e83523afbb59773b25d055c0da9edcd5f80a4c6a6eebad49de1a25 AS docker_cli
FROM composer:2.11.3@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS composer
FROM ghcr.io/sigstore/cosign/cosign:v3.1.6@sha256:7d08ec40d6f6fd9ced81a498c367ee6d4dd90d73218f58a791f78661bdbef769 AS cosign
FROM restic/restic:0.20.0@sha256:93999df80d4ac6cb148e82d2ef1fe6a81996f17ff535e772723538211b31555a AS restic
# The Docker gate, for the tests only (they check the scopes the agent writes with the gate itself);
# the server runs its image (compose.yaml), the same digest (a test keeps them equal).
FROM ghcr.io/yorvolabs/yorvogate:0.5.0-rc.3@sha256:e01d0edf7b80f5df0367ca008244dc8f54c83f931e7d7639237e5d689ebcf61d AS yorvogate
FROM mlocati/php-extension-installer:2.13@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de AS php_extension_installer

FROM php:8.5-cli-alpine@sha256:b9d7db51a2b83c41420ba04de0b90e6078d4b6440e5cc480fc4dc51b18e0b6db AS agent

SHELL ["/bin/ash", "-euo", "pipefail", "-c"]

COPY --from=php_extension_installer /usr/bin/install-php-extensions /usr/local/bin/
# The base image's packages with their fixes (it's rebuilt less often than Alpine fixes them). Their
# versions aren't pinned: the base is (by digest), and the image is rebuilt and scanned in CI and at
# each release; a pinned version would stop every build as soon as Alpine replaces it.
# hadolint ignore=DL3018
RUN apk upgrade --no-cache \
    && install-php-extensions intl pcntl pdo_pgsql opcache \
    && apk add --no-cache ca-certificates curl git openssh-client openssh-keygen tar tini \
    && rm /usr/local/bin/install-php-extensions

COPY --from=docker_cli /usr/local/bin/docker /usr/local/bin/docker
COPY --from=docker_cli /usr/local/libexec/docker/cli-plugins/docker-compose /usr/local/libexec/docker/cli-plugins/docker-compose
COPY --from=docker_cli /usr/local/libexec/docker/cli-plugins/docker-buildx /usr/local/libexec/docker/cli-plugins/docker-buildx
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=cosign /ko-app/cosign /usr/local/bin/cosign
COPY --from=restic /usr/bin/restic /usr/local/bin/restic

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /opt/quire-server
ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1

# Its release ("dev" when built from a checkout); set by the release workflow.
ARG QUIRE_SERVER_VERSION=dev
ENV QUIRE_SERVER_VERSION=${QUIRE_SERVER_VERSION}
LABEL org.opencontainers.image.title="Quire Server" \
      org.opencontainers.image.description="Quire Server's agent: many Quire sites on one machine, behind one front door." \
      org.opencontainers.image.source="https://github.com/quirecms/server" \
      org.opencontainers.image.licenses="MIT" \
      org.opencontainers.image.vendor="YorvoLabs" \
      org.opencontainers.image.version="${QUIRE_SERVER_VERSION}"

COPY --link composer.json composer.lock ./
# Tried once more 60 s later: GitHub, where the packages are downloaded from, answers 5xx now and then
# for a minute (every download of a release's arm64 build got 504, 2026-11-07). The lock decides the
# versions, so a second try installs exactly the same.
RUN composer install --no-dev --no-scripts --no-autoloader --no-progress --no-interaction \
    || { echo 'Composer could not install the packages: trying once more in 60 s.'; sleep 60; \
         composer install --no-dev --no-scripts --no-autoloader --no-progress --no-interaction; } \
    && composer clear-cache

COPY --link bin bin/
COPY --link config config/
# The host's setup for builds (the host-setup service runs it from this image)
COPY --link gate gate/
COPY --link migrations migrations/
COPY --link src src/
COPY --link .env ./
COPY --link --chmod=755 docker/entrypoint.sh /usr/local/bin/quire-server-entrypoint

RUN composer dump-autoload --no-dev --classmap-authoritative \
    && bin/console cache:warmup \
    # No setuid or setgid programs
    && (find / -xdev -perm /6000 -type f -exec chmod a-s {} + 2>/dev/null || true)

HEALTHCHECK --interval=30s --timeout=5s --start-period=60s CMD php -r 'exit(time() - (int) @filemtime("/tmp/quire-server-agent.heartbeat") < 180 ? 0 : 1);'
ENTRYPOINT ["/sbin/tini", "--", "quire-server-entrypoint"]
CMD ["bin/console", "server:agent"]

# For working on the server itself (compose.dev.yaml): the code mounted from the checkout, its dev
# dependencies installed there; the agent's own entry point doesn't run.
FROM agent AS dev
ENV APP_ENV=test APP_DEBUG=1
COPY --from=yorvogate /usr/local/bin/yorvogate /usr/local/bin/yorvogate
# Coverage, for the tests' floor and mutation testing: in development only
COPY --from=php_extension_installer /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pcov && rm /usr/local/bin/install-php-extensions
# PostgreSQL's tools, for the tests that run the server's own restore script on a real PostgreSQL
# (the dev database's major), and jq, for the tests of the release's scripts (the release runner has
# it): in development only
# hadolint ignore=DL3018
RUN apk add --no-cache jq postgresql18-client
WORKDIR /app
ENTRYPOINT []
CMD ["composer", "qa"]

# The agent's image: the default target (the last stage).
FROM agent AS server
