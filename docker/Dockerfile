# syntax=docker/dockerfile:1
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# IRon Table - one image, four roles (app, reverb, worker, scheduler).
# The role is the first argument to the entrypoint (see docker/entrypoint.sh).
#
# Targets:
#   runtime  the production image (default, last stage)   docker compose build
#   test     runtime base + dev packages, for CI tests      docker build --target test
#
# Image versions are pinned in the FROM lines.

# ---------------------------------------------------------------------------
# PHP dependencies, production (no dev packages)
# ---------------------------------------------------------------------------
FROM composer:2.11.3 AS vendor
WORKDIR /app
COPY src/composer.json src/composer.lock ./
# The composer image does not have the runtime PHP extensions (pdo_pgsql,
# pcntl, ...). The base stage has them, so platform checks are skipped here.
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --no-interaction \
        --prefer-dist \
        --ignore-platform-reqs
COPY src/ .
RUN composer dump-autoload \
        --no-dev \
        --no-scripts \
        --optimize \
        --classmap-authoritative

# ---------------------------------------------------------------------------
# PHP dependencies, with dev packages (test target only)
# ---------------------------------------------------------------------------
FROM composer:2.11.3 AS vendor-dev
WORKDIR /app
COPY src/composer.json src/composer.lock ./
RUN composer install \
        --no-scripts \
        --no-autoloader \
        --no-interaction \
        --prefer-dist \
        --ignore-platform-reqs
COPY src/ .
RUN composer dump-autoload --no-scripts --optimize

# ---------------------------------------------------------------------------
# Front-end assets (Vite build)
# ---------------------------------------------------------------------------
FROM node:26.15-alpine AS assets
WORKDIR /app
COPY src/package.json src/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY src/ .
RUN npm run build

# ---------------------------------------------------------------------------
# Base: FrankenPHP, PHP extensions and settings (shared by test and runtime)
# ---------------------------------------------------------------------------
FROM dunglas/frankenphp:1.14.2-php8.4-bookworm AS base

# Debian security updates (CI fails on fixable critical findings), curl for
# health checks, poppler-utils and tesseract-ocr (English) to read scanned
# IR plans, and librsvg2-bin with a font to turn Claude's SVG drawings into PNG
# pictures. The base image tag pins the Debian release.
# A new SECURITY_UPDATES value rebuilds this layer. CI sets the ISO week, so a
# cached build still gets fresh security updates every week.
ARG SECURITY_UPDATES=manual
# hadolint ignore=DL3008
RUN apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && apt-get install -y --no-install-recommends curl poppler-utils tesseract-ocr librsvg2-bin fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions pdo_pgsql intl zip opcache pcntl bcmath redis \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY docker/php/iron-table.ini "$PHP_INI_DIR/conf.d/zz-iron-table.ini"
WORKDIR /app

# ---------------------------------------------------------------------------
# Test: base + dev packages. Runs "php artisan test" in CI. Never deployed.
# ---------------------------------------------------------------------------
FROM base AS test
COPY --from=vendor-dev /app/vendor ./vendor
COPY src/ .
COPY --from=assets /app/public/build ./public/build
# Empty .env: PHPUnit reports Laravel's silenced read of a missing .env as a
# warning. Environment variables still win over the file.
RUN php artisan package:discover --ansi \
    && touch .env
CMD ["php", "artisan", "test"]

# ---------------------------------------------------------------------------
# Runtime: the production image (keep this stage last - it is the default)
# ---------------------------------------------------------------------------
FROM base AS runtime

ARG APP_UID=10001
ARG APP_GID=10001

COPY --from=vendor /app/vendor ./vendor
COPY src/ .
COPY --from=assets /app/public/build ./public/build
COPY docker/entrypoint.sh /usr/local/bin/iron-table-entrypoint
COPY docker/Caddyfile /etc/iron-table/Caddyfile

# Package manifest (Composer scripts were skipped), then the non-root user.
# It can write only storage/, bootstrap/cache/ and the Caddy folders.
RUN php artisan package:discover --ansi \
    && groupadd --gid "${APP_GID}" app \
    && useradd --uid "${APP_UID}" --gid app --no-create-home --shell /usr/sbin/nologin app \
    && mkdir -p storage/framework/cache storage/framework/sessions \
                storage/framework/views storage/logs storage/app/private bootstrap/cache \
    && chown -R app:app storage bootstrap/cache /data/caddy /config/caddy \
    && chmod 0755 /usr/local/bin/iron-table-entrypoint

USER app

# 8080: HTTP. The "https" service in compose.yaml gives HTTPS.
EXPOSE 8080

# The base image's check needs the Caddy admin port, which is off. Each role
# has its own health check in compose.yaml.
HEALTHCHECK NONE

ENTRYPOINT ["iron-table-entrypoint"]
CMD ["app"]
