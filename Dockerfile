# syntax=docker/dockerfile:1.7

ARG PHP_IMAGE=serversideup/php:8.3-fpm-nginx

FROM node:24-bookworm-slim AS frontend

WORKDIR /build

COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

COPY vite.config.js ./
COPY resources ./resources
COPY public ./public

RUN npm run build

FROM ${PHP_IMAGE} AS php-base

USER root
RUN install-php-extensions gd mbstring zip
RUN apt-get update \
    && apt-get install --yes --no-install-recommends --only-upgrade \
        libzstd1 \
        linux-libc-dev \
        login.defs \
        passwd \
    && dpkg --compare-versions "$(dpkg-query --show --showformat='${Version}' libzstd1)" ge '1.5.7+dfsg-1+deb13u1' \
    && dpkg --compare-versions "$(dpkg-query --show --showformat='${Version}' linux-libc-dev)" ge '6.12.122-1' \
    && dpkg --compare-versions "$(dpkg-query --show --showformat='${Version}' login.defs)" ge '1:4.17.5-0+deb13u1' \
    && dpkg --compare-versions "$(dpkg-query --show --showformat='${Version}' passwd)" ge '1:4.17.5-0+deb13u1' \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

FROM php-base AS application-build

COPY composer.json composer.lock ./
RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --optimize-autoloader \
    --prefer-dist

COPY . .
COPY --from=frontend /build/public/build ./public/build

RUN composer dump-autoload \
        --no-dev \
        --no-interaction \
        --no-scripts \
        --classmap-authoritative \
    && php artisan package:discover --ansi \
    && composer check-platform-reqs --no-dev \
    && rm -rf \
        Dockerfile \
        docker \
        package.json \
        package-lock.json \
        render.yaml \
        resources/css \
        resources/js \
        vite.config.js

FROM php-base AS runtime

ENV APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=warning \
    NGINX_WEBROOT=/var/www/html/public \
    PHP_DISPLAY_ERRORS=Off \
    PHP_DISPLAY_STARTUP_ERRORS=Off \
    PHP_MEMORY_LIMIT=256M \
    PHP_MAX_EXECUTION_TIME=120 \
    PHP_MAX_INPUT_TIME=120 \
    PHP_UPLOAD_MAX_FILE_SIZE=25M \
    PHP_POST_MAX_SIZE=27M \
    NGINX_CLIENT_MAX_BODY_SIZE=27M \
    PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    HEALTHCHECK_PATH=/health \
    TMPDIR=/tmp/womatcher \
    PORT=8080

USER root

COPY --from=application-build --chown=www-data:www-data /var/www/html /var/www/html
COPY docker/php/womatcher.ini /usr/local/etc/php/conf.d/zzz-womatcher.ini
COPY docker/start-container.sh /usr/local/bin/womatcher-start

RUN chmod 0755 /usr/local/bin/womatcher-start \
    && mkdir -p \
        /tmp/womatcher \
        /var/www/html/bootstrap/cache \
        /var/www/html/storage/framework/cache/data \
        /var/www/html/storage/framework/sessions \
        /var/www/html/storage/framework/views \
        /var/www/html/storage/logs \
    && chown -R www-data:www-data \
        /tmp/womatcher \
        /var/www/html/bootstrap/cache \
        /var/www/html/storage \
    && chmod 0700 /tmp/womatcher

USER www-data

EXPOSE 8080

ENTRYPOINT ["/usr/local/bin/womatcher-start"]
