#!/bin/sh

set -eu
umask 027

export NGINX_HTTP_PORT="${PORT:-8080}"

if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY must be provided as a persistent runtime secret." >&2
    exit 1
fi

case "${APP_DEBUG:-false}" in
    false|0|"") ;;
    *)
        echo "APP_DEBUG must be false in the production container." >&2
        exit 1
        ;;
esac

php artisan optimize --no-ansi

exec docker-php-serversideup-entrypoint /init
