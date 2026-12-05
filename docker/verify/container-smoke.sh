#!/usr/bin/env bash

set -Eeuo pipefail

image="${1:-womatcher-laravel:verify}"
container="womatcher-verify-${GITHUB_RUN_ID:-local}-$$"
port="${WOM_VERIFY_PORT:-18765}"
fixtures="$(mktemp -d)"
responses="$(mktemp -d)"
app_key="base64:$(openssl rand -base64 32)"
admin_password="$(openssl rand -hex 24)"
database_path=/tmp/verification.sqlite

cleanup() {
    docker rm -f "$container" >/dev/null 2>&1 || true
    rm -rf "$fixtures" "$responses"
}
trap cleanup EXIT

fail() {
    echo "::error::$*" >&2
    docker logs "$container" 2>&1 || true
    exit 1
}

wait_for_health() {
    for _ in {1..60}; do
        if curl --silent --fail "http://127.0.0.1:${port}/health" > "$responses/health.json"; then
            return 0
        fi
        if ! docker inspect --format '{{.State.Running}}' "$container" 2>/dev/null | grep -qx true; then
            fail 'Container exited before becoming healthy.'
        fi
        sleep 2
    done

    fail 'Health endpoint did not become ready within 120 seconds.'
}

assert_status() {
    local expected="$1"
    shift
    local actual
    actual="$(curl --silent --show-error --dump-header "$responses/http-headers" --output "$responses/http-body" --write-out '%{http_code}' --cookie-jar "$responses/cookies" "$@")"
    [[ "$actual" == "$expected" ]] || fail "Expected HTTP ${expected}, received ${actual}: $(cat "$responses/http-body")"
}

chmod 0777 "$fixtures"
docker run --rm \
    --entrypoint php \
    --volume "$PWD/docker/verify/generate-fixtures.php:/verify/generate-fixtures.php:ro" \
    --volume "$fixtures:/fixtures" \
    "$image" \
    /verify/generate-fixtures.php /fixtures

docker run --detach \
    --name "$container" \
    --publish "127.0.0.1:${port}:${port}" \
    --tmpfs /tmp:rw,noexec,nosuid,size=64m,mode=1777 \
    --env "PORT=${port}" \
    --env "APP_KEY=${app_key}" \
    --env "APP_URL=http://127.0.0.1:${port}" \
    --env APP_ENV=production \
    --env APP_DEBUG=false \
    --env LOG_CHANNEL=stderr \
    --env LOG_LEVEL=warning \
    --env SESSION_DRIVER=database \
    --env CACHE_STORE=file \
    --env CACHE_LIMITER=file \
    --env QUEUE_CONNECTION=sync \
    --env DB_CONNECTION=sqlite \
    --env "DB_DATABASE=${database_path}" \
    --env INITIAL_ADMIN_NAME='Container Verification' \
    --env INITIAL_ADMIN_EMAIL=verify@example.invalid \
    --env "INITIAL_ADMIN_PASSWORD=${admin_password}" \
    --env WOM_MAX_UPLOAD_KILOBYTES=64 \
    "$image" >/dev/null

wait_for_health
jq -e '.status == "ok" and length == 1' "$responses/health.json" >/dev/null || fail 'Health response was not the minimal expected JSON.'

docker exec "$container" test -f "$database_path" || fail 'SQLite database was not created during startup.'
docker exec "$container" php artisan migrate:status --no-interaction >/dev/null || fail 'Database migrations were not completed during startup.'

assert_status 302 "http://127.0.0.1:${port}/"
grep -Eiq '^Location: https?://[^/]+/login|^Location: /login' "$responses/http-headers" || fail 'Unauthenticated dashboard request did not redirect to login.'
assert_status 200 --cookie-jar "$responses/cookies" "http://127.0.0.1:${port}/login"
csrf_token="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "$responses/http-body" | head -n 1)"
[[ -n "$csrf_token" ]] || fail 'Login page did not contain a CSRF token.'
login_csrf_token="$csrf_token"
assert_status 302 \
    --cookie "$responses/cookies" \
    --cookie-jar "$responses/cookies" \
    --data-urlencode "_token=${csrf_token}" \
    --data-urlencode email=verify@example.invalid \
    --data-urlencode "password=${admin_password}" \
    "http://127.0.0.1:${port}/login"

assert_status 200 --cookie "$responses/cookies" "http://127.0.0.1:${port}/"
grep -q 'Work Order Matcher' "$responses/http-body" || fail 'Main page did not contain the application title.'
csrf_token="$(sed -n 's/.*<meta name="csrf-token" content="\([^"]*\)".*/\1/p' "$responses/http-body" | head -n 1)"
[[ -n "$csrf_token" ]] || fail 'Authenticated page did not contain a refreshed CSRF token.'
[[ "$csrf_token" != "$login_csrf_token" ]] || fail 'The CSRF token was not rotated after login.'
mapfile -t assets < <(grep -Eo '/build/assets/[^" ]+\.(css|js)' "$responses/http-body" | sort -u)
[[ "${#assets[@]}" -ge 2 ]] || fail 'Compiled CSS and JavaScript asset URLs were not found.'
for asset in "${assets[@]}"; do
    assert_status 200 --cookie "$responses/cookies" "http://127.0.0.1:${port}${asset}"
done

assert_status 200 \
    --cookie "$responses/cookies" \
    --header 'Accept: application/json' \
    --header "X-CSRF-TOKEN: ${csrf_token}" \
    --form "file=@${fixtures}/synthetic-work-orders.pdf;type=application/pdf" \
    "http://127.0.0.1:${port}/api/extract"
jq -e '.ok == true and .diagnostics.fileType == "pdf" and .records[0].identifier == "7654321"' "$responses/http-body" >/dev/null || fail 'Synthetic PDF extraction response was incorrect.'

assert_status 200 \
    --cookie "$responses/cookies" \
    --header 'Accept: application/json' \
    --header "X-CSRF-TOKEN: ${csrf_token}" \
    --form "file=@${fixtures}/synthetic-work-orders.xlsx;type=application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" \
    "http://127.0.0.1:${port}/api/extract"
jq -e '.ok == true and .diagnostics.fileType == "xlsx" and (.records | length) == 2 and .records[1].identifier == "100000001"' "$responses/http-body" >/dev/null || fail 'Synthetic XLSX extraction response was incorrect.'

cat > "$responses/match.json" <<'JSON'
{"records":[{"identifier":"4726170","type":"Sequence","date":"2026-11-01","description":"WINDOW SHADE LOCATED AT 2D IS MISSING","closingSign":"PILOT","closingStation":"ILO","aircraft":"7295","ata":"25-20"},{"identifier":"103030092","type":"ELB WO","date":"2026-11-01","description":"4726170 WINDOW SHADE LOCARED AT 2D IS MISSING","closingSign":"PILOT","closingStation":"ILO","aircraft":"7295","ata":"25-20"}]}
JSON
assert_status 200 \
    --cookie "$responses/cookies" \
    --header 'Accept: application/json' \
    --header "X-CSRF-TOKEN: ${csrf_token}" \
    --header 'Content-Type: application/json' \
    --data-binary "@${responses}/match.json" \
    "http://127.0.0.1:${port}/api/match"
jq -e '.ok == true and .matches[0].sequence == "4726170" and .matches[0].elb == "103030092" and .matches[0].status == "Confirmed"' "$responses/http-body" >/dev/null || fail 'Synthetic matching response was incorrect.'

assert_status 400 --cookie "$responses/cookies" --header 'Accept: application/json' --header "X-CSRF-TOKEN: ${csrf_token}" --request POST "http://127.0.0.1:${port}/api/extract"
jq -e '.ok == false and .error == "Upload one PDF or XLSX file to extract."' "$responses/http-body" >/dev/null || fail 'Missing-upload JSON error contract changed.'
assert_status 404 --cookie "$responses/cookies" --header 'Accept: application/json' "http://127.0.0.1:${port}/api/not-a-route"

cp "$fixtures/synthetic-work-orders.pdf" "$fixtures/oversized.pdf"
dd if=/dev/zero bs=1024 count=65 status=none >> "$fixtures/oversized.pdf"
assert_status 413 \
    --cookie "$responses/cookies" \
    --header 'Accept: application/json' \
    --header "X-CSRF-TOKEN: ${csrf_token}" \
    --form "file=@${fixtures}/oversized.pdf;type=application/pdf" \
    "http://127.0.0.1:${port}/api/extract"
jq -e '.ok == false and (.error | contains("application limit"))' "$responses/http-body" >/dev/null || fail 'Application upload-size error contract changed.'

modules="$(docker exec "$container" php -m)"
for extension in dom fileinfo gd mbstring simplexml xml xmlreader xmlwriter zip; do
    grep -Eiq "^${extension}$" <<< "$modules" || fail "Required PHP extension is missing: ${extension}"
done
[[ "$(docker exec "$container" id -u)" != '0' ]] || fail 'Runtime container is running as root.'
docker exec "$container" sh -c 'test -w /tmp/womatcher && test -w /var/www/html/bootstrap/cache && test -w /var/www/html/storage && test "$(stat -c %a /tmp/womatcher)" = 700 && touch /tmp/womatcher/permission-check && rm /tmp/womatcher/permission-check' || fail 'Runtime writable-directory permissions are incorrect.'
docker exec "$container" php -r 'exit(ini_get("upload_max_filesize") === "25M" && ini_get("post_max_size") === "27M" && ini_get("max_file_uploads") === "1" ? 0 : 1);' || fail 'PHP upload limits do not match the production image contract.'
temporary_uploads="$(docker exec "$container" find /tmp/womatcher -mindepth 1 -maxdepth 1 -printf '%f ')"
[[ -z "$temporary_uploads" ]] || fail "Temporary upload files remained after requests completed: ${temporary_uploads}"

for path in \
    /var/www/html/.env \
    /var/www/html/.env.example \
    /var/www/html/tests \
    /var/www/html/.github \
    /var/www/html/node_modules \
    /var/www/html/vendor/phpunit \
    /var/www/html/vendor/laravel/boost \
    /var/www/html/Dockerfile \
    /var/www/html/docker \
    /var/www/html/package.json \
    /var/www/html/package-lock.json \
    /var/www/html/vite.config.js \
    /var/www/html/resources/css \
    /var/www/html/resources/js; do
    docker exec "$container" test ! -e "$path" || fail "Runtime image contains unnecessary or development-only path: ${path}"
done

docker image inspect "$image" --format '{{range .Config.Env}}{{println .}}{{end}}' | grep -Fq "$app_key" && fail 'Temporary APP_KEY appeared in the image configuration.'
docker history --no-trunc "$image" | grep -Fq "$app_key" && fail 'Temporary APP_KEY appeared in an image layer.'
logs="$(docker logs "$container" 2>&1)"
grep -Fq "$app_key" <<< "$logs" && fail 'Temporary APP_KEY appeared in container logs.'
grep -Eiq '(fatal error|uncaught|exception|stack trace)' <<< "$logs" && fail 'Container logs contain an unexpected application failure.'

echo 'Container verification completed successfully.'
