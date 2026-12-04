import { defineConfig } from '@playwright/test';
import { writeFileSync } from 'node:fs';
import { resolve } from 'node:path';

const browserDatabase = resolve('database/browser-testing.sqlite');
writeFileSync(browserDatabase, '', { flag: 'a' });

export default defineConfig({
    testDir: './tests/Browser',
    fullyParallel: false,
    workers: 1,
    timeout: 60_000,
    expect: { timeout: 10_000 },
    use: {
        baseURL: 'http://127.0.0.1:8765',
        channel: 'chrome',
        headless: true,
        acceptDownloads: true,
        trace: 'retain-on-failure',
    },
    webServer: {
        command: 'php artisan migrate:fresh --force --seed && php artisan serve --host=127.0.0.1 --port=8765 --no-reload',
        url: 'http://127.0.0.1:8765',
        env: {
            ...process.env,
            APP_ENV: 'testing',
            APP_DEBUG: 'false',
            CACHE_STORE: 'file',
            CACHE_LIMITER: 'array',
            LOG_CHANNEL: 'stderr',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: browserDatabase,
            INITIAL_ADMIN_NAME: 'Browser Test Administrator',
            INITIAL_ADMIN_EMAIL: 'browser-admin@example.test',
            INITIAL_ADMIN_PASSWORD: 'Browser-Test-Only-Password-123!',
            SESSION_DRIVER: 'file',
            SESSION_ENCRYPT: 'true',
        },
        timeout: 120_000,
        reuseExistingServer: false,
        stdout: 'pipe',
        stderr: 'pipe',
    },
});
