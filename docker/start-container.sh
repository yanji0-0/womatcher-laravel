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

upload_tmp_directory=/tmp/womatcher
mkdir -p "$upload_tmp_directory"
chmod 0700 "$upload_tmp_directory"

if [ ! -w "$upload_tmp_directory" ]; then
    echo "PHP upload temporary directory is not writable: $upload_tmp_directory" >&2
    exit 1
fi

php artisan optimize --no-ansi

exec docker-php-serversideup-entrypoint /init
