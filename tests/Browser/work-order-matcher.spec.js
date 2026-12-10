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

function selectedSource(sequence, elb, metadata = {}) {
    return {
        sequence: { identifier: sequence, page: 1, row: 1 },
        elb: {
            identifier: elb,
            page: 1,
            row: 2,
            aircraftRegistration: '',
            defectId: '',
            closingDate: '',
            closingStation: '',
            state: '',
            ...metadata,
        },
    };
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
    expect(csv.every((row) => row.split(',').length === 8)).toBe(true);
    expect(csv[0].replace(/^\uFEFF/, '')).toBe('7-digit Sequence No.,9-digit ELB WO,AC_REG,DEFECT_ID,CLOSING_DATE,CLOSING_STATION,STATE,ESIGN DOC');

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
                    { id: 'm-7654321', sequence: '7654321', elb: '100000001', rawSimilarityScore: 99, finalMatchScore: 99, score: 99, scoreThreshold: 80, classification: 'Matched', sourceOccurrenceCount: 1, status: 'Confirmed', explanation: 'Confirmed.', evidence: {}, sourceOccurrence: selectedSource('7654321', '100000001') },
                    { id: 'm-7654322', sequence: '7654322', elb: '100000001', rawSimilarityScore: 91, finalMatchScore: 79.99, score: 79.99, scoreThreshold: 80, classification: 'Needs Review', sourceOccurrenceCount: 1, status: 'Needs Review', explanation: 'Duplicate candidate.', evidence: { date: 'matches', description: 'similar', descriptionSimilarity: 94, closingStation: 'matches', closingSign: 'matches' }, sourceOccurrence: selectedSource('7654322', '100000001') },
                    { id: 'm-7654323', sequence: '7654323', elb: '100000003', rawSimilarityScore: 88, finalMatchScore: 79.99, score: 79.99, scoreThreshold: 80, classification: 'Needs Review', sourceOccurrenceCount: 1, status: 'Needs Review', explanation: 'Manual review.', evidence: { date: 'matches', description: 'similar', descriptionSimilarity: 89, closingStation: 'matches', closingSign: 'matches' }, sourceOccurrence: selectedSource('7654323', '100000003', { aircraftRegistration: 'RP-C123', defectId: '0000003', closingDate: '2026-03-04', closingStation: 'ILO', state: 'CLOSED' }) },
                    { id: 'm-7654324', sequence: '7654324', elb: '100000004', rawSimilarityScore: 65, finalMatchScore: 65, score: 65, scoreThreshold: 80, classification: 'Needs Review', sourceOccurrenceCount: 1, status: 'Needs Review', explanation: 'Low score manual review.', evidence: { date: 'matches', description: 'similar', descriptionSimilarity: 65 }, sourceOccurrence: selectedSource('7654324', '100000004', { aircraftRegistration: 'RP-C124', defectId: '0000004', closingDate: '2026-03-05', closingStation: 'MNL', state: 'CLOSED' }) },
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
    await expect(page.locator('#drawerBody')).toContainText('Description Comparison');
    await expect(page.locator('#drawerBody')).toContainText('Sequence Description');
    await expect(page.locator('#drawerBody')).toContainText('ELB WO Description');
    await expect(page.locator('#drawerBody')).toContainText('Description Similarity');
    await expect(page.locator('#drawerBody')).not.toContainText('HEADER similarity');
    await expect(page.locator('#drawerBody')).not.toContainText('TEXT similarity');
    await page.locator('[data-confirm-review="m-7654322"]').click();
    await expect(page.locator('#toastRegion')).toContainText('Duplicate assignment');
    await page.locator('[data-reject-review="m-7654322"]').click();
    await expect(page.locator('#reviewBody')).toContainText('Rejected matches');

    const confirmRow = page.locator('#reviewBody tr').filter({ hasText: '7654323' });
    await confirmRow.locator('[data-review]').click();
    await page.locator('[data-confirm-review="m-7654323"]').click();
    await expect(page.locator('#reviewDrawer')).not.toHaveClass(/is-open/);
    await expect(page.locator('#toastRegion')).toContainText('Match confirmed');
    await expect(page.locator('#toastRegion')).toContainText('The work order has been moved to Matched.');
    await expect(page.locator('#matchedCount')).toHaveText('2');
    await expect(page.locator('#reviewCount')).toHaveText('2');
    await expect(page.locator('#reviewBody')).not.toContainText('7654323');
    await expect(page.locator('#reviewBody')).not.toContainText('Reviewer confirmed; score classification unchanged');
    await expect(page.locator('#matchedBody')).toContainText('7654323');
    await expect(page.locator('#matchedBody')).toContainText('79.99%');
    await expect(page.locator('#matchedBody')).not.toContainText('Reviewer confirmed; score classification unchanged');
    await expect(page.locator('#matchedBody tr').filter({ hasText: '7654323' }).locator('.action-link.is-reviewed')).toContainText('Reviewed');

    const lowScoreRow = page.locator('#reviewBody tr').filter({ hasText: '7654324' });
    await lowScoreRow.locator('[data-review]').click();
    await page.locator('[data-confirm-review="m-7654324"]').click();
    await expect(page.locator('#matchedCount')).toHaveText('3');
    await expect(page.locator('#reviewCount')).toHaveText('1');
    await expect(page.locator('#matchedBody')).toContainText('7654324');
    await expect(page.locator('#matchedBody')).toContainText('65%');

    // Repeated confirmation must not create duplicate records.
    await page.locator('[data-result-tab="matched"]').click();
    await page.locator('#matchedBody tr').filter({ hasText: '7654323' }).locator('[data-review]').click();
    await page.locator('[data-confirm-review="m-7654323"]').click();
    await expect(page.locator('#matchedCount')).toHaveText('3');
    await expect(page.locator('#matchedBody tr')).toHaveCount(3);

    // Manually confirmed pairs are included in CSV exports.
    await page.locator('#exportBtn').click();
    await expect(page.locator('#exportCount')).toHaveText('3');
    const downloadPromise = page.waitForEvent('download');
    await page.locator('#downloadCsvBtn').click();
    const download = await downloadPromise;
    const csv = readFileSync(await download.path(), 'utf8').replace(/^\uFEFF/, '');
    expect(csv).toContain('7654323');
    expect(csv).toContain('100000003');
    expect(csv).toContain('RP-C123');
    expect(csv).toContain('7654324');
    expect(csv).toContain('100000004');
    expect(csv).toContain('0000004');

    await page.locator('#exportBtn').click();
    const excelDownloadPromise = page.waitForEvent('download');
    await page.locator('#downloadXlsxBtn').click();
    const excelDownload = await excelDownloadPromise;
    expect(excelDownload.suggestedFilename()).toBe('matched-work-order-pairs.xlsx');
    expect(readFileSync(await excelDownload.path()).subarray(0, 2).toString()).toBe('PK');
});

test('uses backend classifications for result tabs, counters, sorting, details, and exports', async ({ page }) => {
    await signIn(page);
    await upload(page, fixtures.xlsx);
    await page.route('**/api/match', async (route) => {
        await route.fulfill({
            contentType: 'application/json',
            body: JSON.stringify({
                ok: true,
                matches: [
                    { id: 'm-100', sequence: '7654321', elb: '100000001', rawSimilarityScore: 100, finalMatchScore: 100, score: 100, scoreThreshold: 80, classification: 'Matched', status: 'Confirmed', sourceOccurrenceCount: 1, evidence: {}, sourceOccurrence: selectedSource('7654321', '100000001') },
                    { id: 'm-80', sequence: '7654323', elb: '100000003', rawSimilarityScore: 80, finalMatchScore: 80, score: 80, scoreThreshold: 80, classification: 'Matched', status: 'Confirmed', sourceOccurrenceCount: 1, evidence: { conflictWarnings: ['Issue date difference exceeds window', 'Closing station differs'] }, sourceOccurrence: selectedSource('7654323', '100000003') },
                    { id: 'm-conflict', sequence: '7654322', elb: '100000002', rawSimilarityScore: 99, finalMatchScore: 79.99, score: 79.99, scoreThreshold: 80, classification: 'Needs Review', status: 'Needs Review', sourceOccurrenceCount: 1, evidence: { conflictWarnings: ['Aircraft registration conflict'] } },
                    { id: 'm-79-99', sequence: '7000002', elb: '100000004', rawSimilarityScore: 79.99, finalMatchScore: 79.99, score: 79.99, scoreThreshold: 80, classification: 'Needs Review', status: 'Needs Review', sourceOccurrenceCount: 1, evidence: {} },
                    { id: 'm-76-1', sequence: '7000003', elb: '100000005', rawSimilarityScore: 76.1, finalMatchScore: 76.1, score: 76.1, scoreThreshold: 80, classification: 'Needs Review', status: 'Needs Review', sourceOccurrenceCount: 1, evidence: {} },
                    { id: 'm-79-999999', sequence: '7000005', elb: '100000006', rawSimilarityScore: 79.999999999, finalMatchScore: 79.999999999, score: 79.999999999, scoreThreshold: 80, classification: 'Needs Review', status: 'Needs Review', sourceOccurrenceCount: 1, evidence: {} },
                    { id: 'm-missing', sequence: '7000004', elb: null, rawSimilarityScore: null, finalMatchScore: null, score: null, scoreThreshold: 80, classification: 'Needs Review', status: 'Unmatched', sourceOccurrenceCount: 1, evidence: {} },
                    {
                        id: 'm-duplicate',
                        sequence: '7000001',
                        elb: '100000007',
                        rawSimilarityScore: 82,
                        finalMatchScore: 79.99,
                        score: 79.99,
                        scoreThreshold: 80,
                        classification: 'Needs Review',
                        status: 'Needs Review',
                        sourceOccurrenceCount: 2,
                        evidence: { conflictWarnings: ['Duplicate Sequence number makes the candidate ambiguous'] },
                        sourceOccurrences: [
                            { source: { sequence: { identifier: '7000001', recordIndex: 0, page: 1, row: 4 }, elb: { identifier: '100000007', recordIndex: 1, page: 1, row: 5 } }, classification: 'Needs Review', status: 'Needs Review', rawSimilarityScore: 82, finalMatchScore: 79.99, evidence: { conflictWarnings: ['Duplicate Sequence number makes the candidate ambiguous'] } },
                            { source: { sequence: { identifier: '7000001', recordIndex: 2, page: 2, row: 7 }, elb: { identifier: '100000007', recordIndex: 1, page: 1, row: 5 } }, classification: 'Needs Review', status: 'Unmatched', rawSimilarityScore: 81, finalMatchScore: 79.99, evidence: { conflictWarnings: ['Duplicate Sequence number makes the candidate ambiguous'] } },
                        ],
                    },
                ],
                performance: { totalMs: 4 },
            }),
        });
    });

    await page.locator('#rerunBtn').click();
    await expect(page.locator('#matchedCount')).toHaveText('2');
    await expect(page.locator('#reviewCount')).toHaveText('6');
    await expect(page.locator('#matchedBody tr')).toHaveCount(2);
    await expect(page.locator('#reviewBody tr')).toHaveCount(6);
    await expect(page.locator('#matchedBody')).not.toContainText('conflict warning');
    await expect(page.locator('#reviewBody')).not.toContainText('conflict warning');

    await page.locator('#matchedSort').selectOption('score-asc');
    await expect(page.locator('#matchedBody tr').first()).toContainText('7654323');
    await page.locator('#matchedSort').selectOption('sequence-desc');
    await expect(page.locator('#matchedBody tr').first()).toContainText('7654323');

    await page.locator('#matchedSearch').fill('7654321');
    await expect(page.locator('#matchedBody tr')).toHaveCount(1);
    await page.locator('#matchedSearch').fill('100000001');
    await expect(page.locator('#matchedBody tr')).toHaveCount(1);
    await page.locator('#matchedSearch').fill('');
    await page.locator('[data-result-tab="review"]').click();
    await page.locator('#reviewScoreSort').selectOption('score-desc');
    await expect(page.locator('#reviewBody tr').first()).toContainText('7000005');
    await expect(page.locator('#reviewBody tr').first()).toContainText('79.99%');
    await page.locator('#reviewBody [data-review]').first().click();
    await expect(page.locator('#drawerBody')).toContainText('Final match score: 79.99%');
    await page.locator('#reviewDrawer .drawer-header button[data-close-drawer]').click();
    await page.locator('#reviewSearch').fill('100000005');
    await expect(page.locator('#reviewBody tr')).toHaveCount(1);
    await page.locator('#reviewSearch').fill('7000001');
    await expect(page.locator('#reviewBody tr')).toHaveCount(1);
    await expect(page.locator('#reviewBody')).toContainText('2 source occurrences');
    await page.locator('#reviewBody [data-review]').click();
    await expect(page.locator('#drawerBody')).toContainText('Original source occurrences (2)');
    await expect(page.locator('#drawerBody')).toContainText('Page 2 · Row 7');
    await expect(page.locator('#drawerBody')).toContainText('Unmatched · Needs Review');
    await page.locator('#reviewDrawer .drawer-header button[data-close-drawer]').click();

    await page.locator('#reviewSearch').fill('7654322');
    await page.locator('#reviewBody [data-review]').click();
    await expect(page.locator('#drawerBody')).toContainText('Raw similarity score: 99%');
    await expect(page.locator('#drawerBody')).toContainText('Final match score: 79.99%');
    await expect(page.locator('#drawerBody')).toContainText('Aircraft registration conflict');
    await page.locator('#reviewDrawer .drawer-header button[data-close-drawer]').click();

    await page.locator('#exportBtn').click();
    await expect(page.locator('#exportCount')).toHaveText('2');
    const downloadPromise = page.waitForEvent('download');
    await page.locator('#downloadCsvBtn').click();
    const download = await downloadPromise;
    expect(readFileSync(await download.path(), 'utf8').trim().split(/\r?\n/)).toHaveLength(3);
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
                        rawSimilarityScore: 60,
                        finalMatchScore: 60,
                        score: 60,
                        scoreThreshold: 80,
                        classification: 'Needs Review',
                        sourceOccurrenceCount: 1,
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
