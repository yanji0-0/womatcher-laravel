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

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    database_path="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    database_directory=$(dirname "$database_path")

    mkdir -p "$database_directory"
    touch "$database_path"

    if [ ! -w "$database_path" ]; then
        echo "SQLite database is not writable: $database_path" >&2
        exit 1
    fi
fi

php artisan migrate --force --no-interaction --no-ansi

if [ -n "${INITIAL_ADMIN_NAME:-}${INITIAL_ADMIN_EMAIL:-}${INITIAL_ADMIN_PASSWORD:-}" ]; then
    if [ -z "${INITIAL_ADMIN_NAME:-}" ] || [ -z "${INITIAL_ADMIN_EMAIL:-}" ] || [ -z "${INITIAL_ADMIN_PASSWORD:-}" ]; then
        echo "INITIAL_ADMIN_NAME, INITIAL_ADMIN_EMAIL, and INITIAL_ADMIN_PASSWORD must all be provided when seeding the initial administrator." >&2
        exit 1
    fi

    php artisan db:seed --class=AdminSeeder --force --no-interaction --no-ansi
fi

php artisan optimize --no-ansi

exec docker-php-serversideup-entrypoint /init
