import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync, unlinkSync } from 'node:fs';

const fixtures = JSON.parse(execFileSync('php', ['tests/Browser/generate-fixtures.php'], { encoding: 'utf8' }));

test.afterAll(() => {
    unlinkSync(fixtures.xlsx);
    unlinkSync(fixtures.pdf);
});

async function upload(page, path) {
    await page.locator('#sourceInput').setInputFiles(path);
    await expect(page.locator('#sourceFiles')).toContainText('Extraction complete');
}

async function signIn(page) {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('browser-admin@example.test');
    await page.getByLabel('Password', { exact: true }).fill('Browser-Test-Only-Password-123!');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL('/');
}

test('keeps account controls readable and in-bounds on mobile', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const page = await context.newPage();

    await signIn(page);

    await expect(page.locator('.account-identity')).toBeVisible();
    await expect(page.locator('.account-avatar')).toHaveText('B');
    await expect(page.locator('.account-identity .account-role')).toHaveText('Admin');
    await expect(page.locator('.account-dropdown')).toBeHidden();
    await expect(page.getByRole('button', { name: 'Log out' })).toBeHidden();
    await page.locator('.account-identity').click();
    await expect(page.locator('.account-dropdown')).toContainText('browser-admin@example.test');
    await expect(page.getByRole('link', { name: 'Admin dashboard' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Log out' })).toBeVisible();
    expect(await page.locator('.topbar').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('.account-dropdown')).toBeHidden();
    await page.locator('.account-identity').click();
    await page.getByRole('button', { name: 'Log out' }).click();
    await expect(page).toHaveURL(/\/login$/);

    await context.close();
});

test('loads and processes real PDF and XLSX files through Laravel', async ({ browser, page }) => {
    const consoleErrors = [];
    let matchingRequestPayload;
    page.on('console', (message) => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });
    page.on('request', (request) => {
        if (request.url().endsWith('/api/match') && request.method() === 'POST') {
            matchingRequestPayload = JSON.parse(request.postData());
        }
    });

    await signIn(page);
    await expect(page).toHaveTitle(/Work Order Matcher/);
    await expect(page.locator('#workspaceView')).toBeVisible();

    await upload(page, fixtures.pdf);
    await expect(page.locator('#recordMetric')).toHaveText('1');
    await page.locator('.file-remove').click();
    await page.locator('#modalConfirmBtn').click();
    await expect(page.locator('#recordMetric')).toHaveText('0');

    await upload(page, fixtures.xlsx);
    await expect(page.locator('#recordMetric')).toHaveText('6');
    await page.locator('[data-view="records"]').click();
    await expect(page.locator('#recordsBody tr')).toHaveCount(6);
    await expect(page.locator('#recordsBody')).toContainText('REPLACE LEFT NAVIGATION LIGHT ASSEMBLY');

    await page.locator('[data-view="workspace"]').click();
    await page.locator('#rerunBtn').click();
    await expect(page.locator('#matchesView')).toHaveClass(/is-active/);
    expect(matchingRequestPayload.records[0]).toHaveProperty('issueDate');
    expect(matchingRequestPayload.records[0]).not.toHaveProperty('sourceText');
    await expect(page.locator('#matchedCount')).toHaveText('3');
    await expect(page.locator('#reviewCount')).toHaveText('0');

    const downloadPromise = page.waitForEvent('download');
    await page.locator('#exportBtn').click();
    await page.locator('#downloadCsvBtn').click();
    const download = await downloadPromise;
    const csv = readFileSync(await download.path(), 'utf8').trim().split(/\r?\n/);
    expect(csv).toHaveLength(4);
    expect(csv.every((row) => row.split(',').length === 2)).toBe(true);
    expect(csv[0]).toBe('7-digit Sequence No.,9-digit ELB WO');

    await page.locator('[data-view="workspace"]').click();
    await page.locator('#resetBtn').click();
    await page.locator('#modalConfirmBtn').click();
    await expect(page.locator('#matchCountTab')).toHaveText('0');
    await expect(page.locator('#recordMetric')).toHaveText('6');

    await page.locator('[data-view="workspace"]').click();
    await page.locator('#rerunBtn').click();
    await expect(page.locator('#matchedCount')).toHaveText('3');

    const isolatedContext = await browser.newContext();
    const isolatedPage = await isolatedContext.newPage();
    await signIn(isolatedPage);
    await expect(isolatedPage.locator('#recordMetric')).toHaveText('0');
    await isolatedContext.close();

    await page.locator('[data-view="workspace"]').click();
    await page.locator('.file-remove').click();
    await page.locator('#modalConfirmBtn').click();
    await expect(page.locator('#recordMetric')).toHaveText('0');

    await page.locator('#newSessionBtn').click();
    await page.locator('#modalConfirmBtn').click();
    await expect(page.locator('#toastRegion')).toContainText('New session started');
    expect(consoleErrors).toEqual([]);
});

test('supports manual confirmation and rejection while blocking duplicate ELB assignments', async ({ page }) => {
    await signIn(page);
    await upload(page, fixtures.xlsx);
    await page.route('**/api/match', async (route) => {
        await route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                ok: true,
                matches: [
                    { id: 'm-7654321', sequence: '7654321', elb: '100000001', score: 99, status: 'Confirmed', explanation: 'Confirmed.', evidence: {} },
                    { id: 'm-7654322', sequence: '7654322', elb: '100000001', score: 91, status: 'Needs Review', explanation: 'Duplicate candidate.', evidence: { date: 'matches', description: 'similar', descriptionSimilarity: 94, closingStation: 'matches', closingSign: 'matches' } },
                    { id: 'm-7654323', sequence: '7654323', elb: '100000003', score: 88, status: 'Needs Review', explanation: 'Manual review.', evidence: { date: 'matches', description: 'similar', descriptionSimilarity: 89, closingStation: 'matches', closingSign: 'matches' } },
                ],
                performance: { totalMs: 4 },
            }),
        });
    });

    await page.locator('#rerunBtn').click();
    await page.locator('[data-result-tab="review"]').click();
    const duplicateRow = page.locator('#reviewBody tr').filter({ hasText: '7654322' });
    await duplicateRow.locator('[data-review]').click();
    await expect(page.locator('#drawerBody')).toContainText('ISSUE_DATE');
    await expect(page.locator('#drawerBody')).toContainText('CLOSING_DATE');
    await expect(page.locator('#drawerBody')).toContainText('HEADER');
    await expect(page.locator('#drawerBody')).toContainText('TEXT');
    await page.locator('[data-confirm-review="m-7654322"]').click();
    await expect(page.locator('#toastRegion')).toContainText('Duplicate assignment');
    await page.locator('[data-reject-review="m-7654322"]').click();
    await expect(page.locator('#reviewBody')).toContainText('Rejected matches');

    const confirmRow = page.locator('#reviewBody tr').filter({ hasText: '7654323' });
    await confirmRow.locator('[data-review]').click();
    await page.locator('[data-confirm-review="m-7654323"]').click();
    await expect(page.locator('#matchedCount')).toHaveText('2');
    await expect(page.locator('#reviewCount')).toHaveText('1');
});

test('shows reference validation separately from matching evidence', async ({ page }) => {
    await signIn(page);
    await page.route('**/api/extract', async (route) => {
        await route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                ok: true,
                records: [
                    { identifier: '7654321', woNumber: '7654321', type: 'Sequence', recordType: 'Sequence', description: 'CHECK ACCESS PANEL', closingSign: 'SYN+00007', closingStation: 'ZZZ', closingSignReferenceStatus: 'UNKNOWN', closingStationReferenceStatus: 'RECOGNIZED', aircraft: 'RP-C123', ac: 'RP-C123', valid: true },
                    { identifier: '100000001', woNumber: '100000001', type: 'ELB WO', recordType: 'ELB WO', description: 'INSPECT OXYGEN MASK', closingSign: 'OTHER+00001', closingStation: 'TST', closingSignReferenceStatus: 'UNAVAILABLE', closingStationReferenceStatus: 'AMBIGUOUS', aircraft: 'RP-C123', ac: 'RP-C123', valid: true },
                ],
                diagnostics: { fileType: 'xlsx', parsedRows: 2, characters: 100, detectedIdentifiers: 2, rejectedRows: 0, warnings: [] },
                preview: null,
            }),
        });
    });
    await page.route('**/api/match', async (route) => {
        await route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                ok: true,
                matches: [
                    {
                        id: 'm-7654321',
                        sequence: '7654321',
                        elb: '100000001',
                        score: 60,
                        status: 'Needs Review',
                        explanation: 'Manual review required.',
                        evidence: { closingStation: 'matches', closingSign: 'differs' },
                    },
                ],
                performance: { totalMs: 4 },
            }),
        });
    });

    await upload(page, fixtures.xlsx);
    await page.locator('#rerunBtn').click();
    await page.locator('[data-result-tab="review"]').click();
    await page.locator('#reviewBody [data-review]').click();

    await expect(page.locator('#drawerBody')).toContainText('Reference: Recognized');
    await expect(page.locator('#drawerBody')).toContainText('Reference: Unknown');
    await expect(page.locator('#drawerBody')).toContainText('Reference: Ambiguous');
    await expect(page.locator('#drawerBody')).toContainText('Reference: Unavailable');
});

test('keeps records when matching fails and exposes loading and validation errors', async ({ page }) => {
    let matchRequests = 0;
    await signIn(page);
    await upload(page, fixtures.xlsx);
    await page.route('**/api/match', async (route) => {
        matchRequests++;
        await new Promise((resolve) => setTimeout(resolve, 500));
        await route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ ok: false, error: 'Controlled matching failure.' }) });
    });

    await page.locator('#rerunBtn').click();
    await expect(page.locator('#loadingOverlay')).toHaveClass(/is-open/);
    await page.evaluate(() => document.querySelector('#rerunBtn').click());
    await expect(page.locator('#loadingOverlay')).not.toHaveClass(/is-open/);
    await expect(page.locator('#toastRegion')).toContainText('Controlled matching failure.');
    await expect(page.locator('#recordMetric')).toHaveText('6');
    expect(matchRequests).toBe(1);

    await page.locator('#newSessionBtn').click();
    await page.locator('#modalConfirmBtn').click();
    await page.locator('#sourceInput').setInputFiles({ name: 'invalid.txt', mimeType: 'text/plain', buffer: Buffer.from('invalid') });
    await expect(page.locator('#toastRegion')).toContainText('Only PDF and XLSX files can be uploaded.');

    await page.locator('#sourceInput').setInputFiles({ name: 'invalid.pdf', mimeType: 'application/pdf', buffer: Buffer.from('not a PDF') });
    await expect(page.locator('#sourceFiles')).toContainText('Extraction failed');
    await expect(page.locator('#sourceFiles')).toContainText('The uploaded file is not a valid PDF.');
    await expect(page.locator('#toastRegion')).toContainText('The uploaded file is not a valid PDF.');
});

test('escapes extracted spreadsheet content before rendering it', async ({ page }) => {
    await page.route('**/api/extract', async (route) => {
        await route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                ok: true,
                records: [{ identifier: '7654321', type: 'Sequence', date: '<img src=x onerror="window.__womDateXss=true">', description: '<img src=x onerror="window.__womXss=true">', page: 1, row: 1, valid: true }],
                diagnostics: { fileType: 'pdf', characters: 45, detectedIdentifiers: 1, parsedRows: 1, rejectedRows: 0, warnings: [] },
                preview: null,
            }),
        });
    });

    await signIn(page);
    await page.locator('#sourceInput').setInputFiles({ name: 'safe.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4') });
    await expect(page.locator('#sourceFiles')).toContainText('Extraction complete');
    await page.locator('[data-view="records"]').click();
    await expect(page.locator('#recordsBody')).toContainText('<img src=x onerror="window.__womXss=true">');
    expect(await page.evaluate(() => window.__womXss)).toBeUndefined();
    expect(await page.evaluate(() => window.__womDateXss)).toBeUndefined();
});
