# syntax=docker/dockerfile:1
#
# Targets:
#   prod  — the shipped image (build with --target prod): Alpine, no build tools,
#           everything persistent under /app/data.
#   dev   — local development image (docker-compose.yml), code bind-mounted. It is the
#           last stage, so a build with no target still gives the dev image.

ARG FRANKENPHP=1.13-php8.5

############################ prod: shared runtime base ############################
FROM dunglas/frankenphp:${FRANKENPHP}-alpine AS base

RUN install-php-extensions pdo_sqlite intl zip pcntl opcache

WORKDIR /app

############################ prod: PHP dependencies ############################
FROM base AS vendor

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-scripts --no-autoloader --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction

############################ prod: front-end build ############################
FROM node:22-alpine AS assets

WORKDIR /app
COPY package.json package-lock.json vite.config.js ./
COPY resources ./resources
RUN npm ci --no-audit --no-fund && npm run build

############################ prod: runtime ############################
FROM base AS prod

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-swag.ini"
COPY docker/opcache.ini "$PHP_INI_DIR/conf.d/zz-opcache.ini"

RUN apk add --no-cache su-exec \
 && addgroup -g 1000 app && adduser -D -u 1000 -G app app

COPY --from=vendor --chown=app:app /app /app
COPY --from=assets --chown=app:app /app/public/build /app/public/build

# Persistent state lives in /app/data (one volume); uploaded media is redirected there.
RUN mkdir -p data storage/app/private storage/app/public storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && rm -rf storage/app/private/media \
 && ln -s /app/data/media storage/app/private/media \
 && ln -s /app/storage/app/public public/storage \
 && ln -s /app/docker/artisan /usr/local/bin/artisan \
 && mkdir -p /config/psysh \
 && chown -R app:app /app/data /app/storage /app/bootstrap/cache /app/public /config/caddy /config/psysh /data/caddy

# Release builds pass the tag (v1.2.3); the footer shows it without the "v". Unset means "dev".
ARG APP_VERSION=dev
ENV APP_VERSION=${APP_VERSION#v} \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stack \
    LOG_STACK=stderr,data \
    DB_CONNECTION=sqlite \
    DB_DATABASE=/app/data/db/swag.sqlite \
    SWAG_DATA_PATH=/app/data \
    APP_PORT=8080 \
    SERVER_NAME=:8080

# Starts as root only to fix /app/data ownership; entry.sh drops to `app` for everything else.
EXPOSE 8080
VOLUME ["/app/data"]
ENTRYPOINT ["/app/docker/entry.sh"]

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${APP_PORT}/up" || exit 1

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]

############################ dev (default) ############################
FROM dunglas/frankenphp:1-php8.5 AS dev

RUN install-php-extensions pdo_sqlite intl zip pcntl

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ARG UID=1000
ARG GID=1000
RUN groupadd -g ${GID} app \
 && useradd -u ${UID} -g app -m app \
 && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
 && chown -R app:app /config/caddy /data/caddy

USER app
ENV SERVER_NAME=:80
WORKDIR /app
