# Work Order Matcher

Laravel application for extracting work-order records from PDF/XLSX files and matching 7-digit Sequence records with 9-digit ELB work orders. It is database-free: uploads use PHP temporary storage, working records remain in browser memory, and no user accounts are persisted.

## Local requirements

PHP 8.3, Composer 2, Node.js 24, and npm are required for local development. Docker Engine with BuildKit is required for container verification.

```bash
composer install
cp .env.example .env
php artisan key:generate
npm ci
npm run build
php artisan test
```

## Production Docker image

The multi-stage `Dockerfile` builds Vite assets with Node, installs Composer dependencies with `--no-dev --optimize-autoloader`, and serves Laravel through NGINX and PHP-FPM. It does not use `php artisan serve`. The runtime process is the unprivileged `www-data` user.

```bash
docker build --pull -t womatcher-laravel:local .
docker run --rm -p 18080:18080 \
  -e PORT=18080 \
  -e APP_KEY='base64:replace-with-key-generate-output' \
  -e APP_URL='http://localhost:18080' \
  womatcher-laravel:local
```

Verify `http://localhost:18080/health` returns `{"status":"ok"}`, then test the root page, PDF/XLSX extraction, matching, and CSV export.

## Render deployment

The included `render.yaml` defines one Docker web service with no database or persistent disk.

1. Push the reviewed repository to a private Git provider repository.
2. In Render, select **New > Blueprint** and connect that repository.
3. Confirm that Render detects `render.yaml` and one Docker web service.
4. Set `APP_KEY` to the complete output of `php artisan key:generate --show`. Keep it unchanged across deployments.
5. Set `APP_URL` to the final HTTPS service URL, such as `https://womatcher-laravel.onrender.com`.
6. Review the unauthenticated-API warning below before creating the service.
7. Create the Blueprint, wait for `/health` to pass, then perform the full smoke test.

Render supplies `PORT`; the startup script maps it to NGINX. TLS terminates at Render's proxy, and Laravel trusts forwarded host/protocol headers so HTTPS detection and HSTS are correct.

## Environment variables

| Variable | Required | Production setting |
|---|---:|---|
| `APP_KEY` | Yes | Persistent secret from `php artisan key:generate --show` |
| `APP_URL` | Yes | Actual HTTPS Render/custom-domain URL |
| `APP_ENV` | Yes | `production` |
| `APP_DEBUG` | Yes | `false`; startup rejects another value |
| `LOG_CHANNEL` | Yes | `stderr` |
| `LOG_LEVEL` | No | `warning` |
| `SESSION_DRIVER` | Yes | `array`; server sessions are unused |
| `CACHE_STORE`, `CACHE_LIMITER` | Yes | `file`; used for rate limiting |
| `QUEUE_CONNECTION` | Yes | `sync` |
| `WOM_MAX_UPLOAD_KILOBYTES` | No | `25600` (25 MB) |
| `WOM_MAX_MATCH_RECORDS` | No | `5000` |
| `WOM_PROCESSING_REQUESTS_PER_MINUTE` | No | `30` per client IP |
| `PHP_UPLOAD_MAX_FILE_SIZE` | No | `25M` |
| `PHP_POST_MAX_SIZE` | No | `27M` for multipart overhead |
| `NGINX_CLIENT_MAX_BODY_SIZE` | No | `27M` |
| `PHP_MEMORY_LIMIT` | No | `256M` |
| `PHP_MAX_EXECUTION_TIME` | No | `120` seconds |

Never commit `.env` files or secrets. Do not regenerate `APP_KEY` at container startup.

## Health and temporary storage

`GET /health` returns minimal JSON and HTTP 200 after Laravel boots. It does not call extraction, matching, a database, or an external service. Docker and Render both use it.

The application accepts one PDF/XLSX at a time. Laravel limits files to 25 MB; PHP and NGINX allow 27 MB bodies for multipart overhead. Uploads use `/tmp/womatcher`, which is private to `www-data` and ephemeral. Requests rejected by NGINX/PHP before Laravel runs may not receive Laravel's JSON 413 response.

Extraction validation errors include `diagnostics.failedRules`; PHP upload failures also include the numeric and symbolic PHP upload error code. Requests rejected at `post_max_size` identify that server limit separately. Check the web/FPM PHP configuration and temporary-directory permissions when diagnosing deployed uploads; CLI `php -i` values may differ.

Render's filesystem is ephemeral by default. That is intentional: uploads, rate-limit counters, and runtime caches need not survive restarts. Do not add persistent storage for operational documents.

## Free-tier limitations

Render free services can spin down after inactivity, restart at any time, have no persistent disk, and are not recommended for production workloads. Cold starts can delay the first request. The free service is memory-constrained, so PHP-FPM is configured for one request worker.

## Security warning

The extraction and matching APIs are intentionally unauthenticated. Anyone who can reach the URL can submit documents and consume CPU/memory within configured limits. Rate limiting, validation, security headers, and resource limits reduce abuse but do not provide authorization or document confidentiality.

Do not use this public configuration for sensitive operational documents. Add an approved access-control layer, private network boundary, or authenticated gateway first. Never put real company work orders in source control, fixtures, logs, support tickets, or screenshots.

## Verification and troubleshooting

Every push to `main`, pull request, or manual run executes `.github/workflows/docker-verify.yml`. The workflow builds the production image without publishing it, binds the container only to runner localhost on a non-default port, and uses a generated test-only `APP_KEY`. It verifies health, compiled assets, synthetic PDF/XLSX extraction, synthetic matching, error responses, upload limits, PHP extensions, non-root permissions, temporary-file cleanup, runtime image contents, and container logs. Trivy records all vulnerability and secret findings, then fails on fixable HIGH or CRITICAL findings; its complete SARIF report is retained as a private workflow artifact for 14 days.

To run the same smoke checks locally when Docker, Bash, OpenSSL, cURL, and jq are available:

```bash
docker build --pull -t womatcher-laravel:verify .
bash docker/verify/container-smoke.sh womatcher-laravel:verify
```

```bash
php artisan test --compact
npm run test:frontend
npm run build
npm run test:browser
vendor/bin/pint --format agent
composer validate --no-check-publish
composer audit
npm audit --audit-level=moderate
```

- **Container exits:** provide `APP_KEY` and ensure `APP_DEBUG=false`.
- **No open port:** confirm `PORT` is set and NGINX starts on it.
- **413 before Laravel JSON:** keep PHP/NGINX body limits above the application limit.
- **502 or worker termination:** inspect memory/timeout logs before raising limits.
- **Missing assets:** confirm the Vite stage produced `public/build/manifest.json`.
- **Wrong HTTP URLs or no HSTS:** ensure `APP_URL` is HTTPS and the proxy sends `X-Forwarded-Proto`.
- **Rate limits reset:** expected after an ephemeral instance restart.

## Rollback

Use Render deploy history to redeploy the last known-good revision while retaining the same `APP_KEY` and environment values. Recheck `/health`, the root page, PDF/XLSX extraction, matching, and export. Uploaded files are deliberately not recoverable.

---

## Laravel framework reference

<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

In addition, [Laracasts](https://laracasts.com) contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

You can also watch bite-sized lessons with real-world projects on [Laravel Learn](https://laravel.com/learn), where you will be guided through building a Laravel application from scratch while learning PHP fundamentals.

## Agentic Development

Laravel's predictable structure and conventions make it ideal for AI coding agents like Claude Code, Cursor, and GitHub Copilot. Install [Laravel Boost](https://laravel.com/docs/ai) to supercharge your AI workflow:

```bash
composer require laravel/boost --dev

php artisan boost:install
```

Boost provides your agent 15+ tools and skills that help agents build Laravel applications while following best practices.

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
