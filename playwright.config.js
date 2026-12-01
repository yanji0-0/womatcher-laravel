import { defineConfig } from '@playwright/test';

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
        command: 'php artisan serve --host=127.0.0.1 --port=8765 --no-reload',
        url: 'http://127.0.0.1:8765',
        env: {
            ...process.env,
            APP_ENV: 'production',
            APP_DEBUG: 'false',
            CACHE_STORE: 'file',
            LOG_CHANNEL: 'stderr',
            SESSION_DRIVER: 'array',
        },
        timeout: 120_000,
        reuseExistingServer: false,
        stdout: 'pipe',
        stderr: 'pipe',
    },
});
