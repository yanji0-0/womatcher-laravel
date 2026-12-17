import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, unlinkSync } from 'node:fs';
import { resolve } from 'node:path';

const fixtures = JSON.parse(execFileSync('php', ['tests/Browser/generate-acceptance-fixtures.php'], { encoding: 'utf8' }));
const screenshotDirectory = resolve('test-results/b7');

test.setTimeout(120_000);

mkdirSync(screenshotDirectory, { recursive: true });

test.afterAll(() => Object.values(fixtures).forEach(path => {
    if (existsSync(path)) {
        unlinkSync(path);
    }
}));

async function signIn(page) {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('browser-admin@example.test');
    await page.getByLabel('Password', { exact: true }).fill('Browser-Test-Only-Password-123!');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL('/');
}

async function setTheme(page, theme) {
    const activeTheme = await page.locator('html').getAttribute('data-theme');
    if (activeTheme !== theme) {
        await page.locator('#themeToggle').click();
    }
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await expect(page.locator('#themeToggle')).toHaveAttribute('aria-pressed', String(theme === 'dark'));
}

async function workspace(page) {
    return page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()).then(payload => payload.workspace));
}

async function openCombinedWorkspace(page, theme, fixture = fixtures.combined) {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
    await setTheme(page, theme);
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixture);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await expect(page.locator('#mappingStatus')).toContainText('Upload and column mapping validated.');
}

async function extractAndMatch(page, expectedNeedsReview = 1) {
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await expect(page.locator('#datasetBody')).not.toBeEmpty();
    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    await expect(page.locator('#matchingSummary')).toContainText(`Needs Review${expectedNeedsReview}`);
}

async function openNeedsReview(page) {
    const loaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await loaded;
    const reviewButtons = page.locator('#matchingBody').getByRole('button', { name: 'View Details' });
    await expect(reviewButtons).toHaveCount(1);
    await reviewButtons.first().click();
    await expect(page.locator('#matchingInspector')).toContainText('Eligible ETL candidates (2)');
}

async function screenshot(page, name) {
    await page.screenshot({ path: resolve(screenshotDirectory, name), fullPage: true });
}

async function contrast(page, selector) {
    return page.locator(selector).first().evaluate(element => {
        const parse = value => {
            const channels = value.match(/[\d.]+/g)?.map(Number) ?? [];
            return { red: channels[0] ?? 0, green: channels[1] ?? 0, blue: channels[2] ?? 0, alpha: channels[3] ?? 1 };
        };
        const blend = (front, back) => ({
            red: front.red * front.alpha + back.red * (1 - front.alpha),
            green: front.green * front.alpha + back.green * (1 - front.alpha),
            blue: front.blue * front.alpha + back.blue * (1 - front.alpha),
            alpha: 1,
        });
        const effectiveBackground = target => {
            const layers = [];
            for (let current = target; current; current = current.parentElement) {
                layers.push(parse(getComputedStyle(current).backgroundColor));
            }
            return layers.reverse().reduce((background, layer) => blend(layer, background), { red: 255, green: 255, blue: 255, alpha: 1 });
        };
        const luminance = color => {
            const channel = value => {
                const normalized = value / 255;
                return normalized <= 0.04045 ? normalized / 12.92 : ((normalized + 0.055) / 1.055) ** 2.4;
            };
            return 0.2126 * channel(color.red) + 0.7152 * channel(color.green) + 0.0722 * channel(color.blue);
        };
        const foreground = parse(getComputedStyle(element).color);
        const background = effectiveBackground(element);
        const light = Math.max(luminance(foreground), luminance(background));
        const dark = Math.min(luminance(foreground), luminance(background));
        return { ratio: Number(((light + 0.05) / (dark + 0.05)).toFixed(2)), foreground, background };
    });
}

for (const theme of ['light', 'dark']) {
    test(`${theme} mode renders the complete Acceptance workflow readably`, async ({ page }) => {
        test.setTimeout(120_000);
        await openCombinedWorkspace(page, theme);
        await expect(page.getByRole('navigation', { name: 'Matching tools' })).toBeVisible();
        await expect(page.locator('.workflow-steps .is-current')).toHaveCount(6);
        await expect(page.locator('.workflow-steps .is-current').nth(1)).toContainText('Validate');
        await expect(page.locator('.worksheet-select').first()).toBeVisible();
        await expect(page.locator('.header-row-input').first()).toBeVisible();
        await expect(page.locator('.mapping-table .select-control').first()).toBeVisible();
        await screenshot(page, `${theme}-upload-mapping.png`);

        await page.locator('#extractDatasetBtn').click();
        await expect(page.locator('#datasetWorkspace')).toBeVisible();
        await expect(page.locator('#datasetSummary')).toContainText('AIM');
        await expect(page.locator('#datasetSearch')).toBeVisible();
        await expect(page.locator('#datasetPagination')).toBeVisible();
        await page.getByRole('button', { name: 'Inspect' }).first().click();
        await expect(page.locator('#recordInspector')).toContainText('Original values');
        await page.locator('#recordInspector').getByRole('button', { name: 'Close' }).click();
        await page.getByRole('button', { name: 'Run Matching' }).click();
        await expect(page.locator('#matchingSummary')).toContainText('Matched2');
        await expect(page.locator('#matchingBody .is-matched').first()).toBeVisible();
        await expect(page.locator('#matchingBody .is-needs-review').first()).toBeVisible();
        await expect(page.locator('#matchingBody .is-unmatched').first()).toBeVisible();
        await screenshot(page, `${theme}-matching-results.png`);
        const statusContrasts = {
            matched: await contrast(page, '.matching-status.is-matched'),
            needsReview: await contrast(page, '.matching-status.is-needs-review'),
            unmatched: await contrast(page, '.matching-status.is-unmatched'),
        };

        await openNeedsReview(page);
        await expect(page.locator('.review-candidate').first()).toContainText('Available');
        await page.locator('input[name="reviewCandidate"]').nth(1).check();
        await expect(page.locator('.selected-candidate-summary')).toContainText('ETL row 4');
        await page.locator('#matchingInspector textarea').fill(`${theme} visual verification note`);
        await screenshot(page, `${theme}-candidate-comparison.png`);
        const noteContrast = await contrast(page, '.review-note textarea');

        const beforeConfirmation = await workspace(page);
        await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
        await expect(page.locator('#acceptanceConfirmDialog')).toBeVisible();
        await expect(page.locator('#acceptanceConfirmDialog')).toContainText('COMBINED REVIEW B');
        await screenshot(page, `${theme}-confirmation-dialog.png`);
        await page.locator('#acceptanceConfirmSubmit').click();
        await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
        await page.locator('#matchingClassification').selectOption('matched');
        await page.locator('#matchingSearch').fill('5J002');
        await expect(page.locator('#matchingBody')).toContainText('5J002');
        await page.locator('#matchingBody tr').filter({ hasText: '5J002' }).getByRole('button', { name: 'View Details' }).click();
        await expect(page.locator('#matchingInspector')).toContainText('Browser Test Administrator');
        await expect(page.locator('#matchingInspector')).toContainText(`${theme} visual verification note`);

        await page.locator('#rerunMatchingBtn').click();
        await expect(page.locator('#acceptanceDestructiveDialog')).toBeVisible();
        await expect(page.locator('#acceptanceDestructiveDialog')).toContainText('1 manual confirmation');
        await screenshot(page, `${theme}-destructive-warning.png`);
        await page.locator('#acceptanceDestructiveDialog').getByRole('button', { name: 'Cancel' }).last().click();

        const afterCancel = await workspace(page);
        expect(afterCancel.dataset.id).toBe(beforeConfirmation.dataset.id);
        expect(afterCancel.matching.run_id).toBe(beforeConfirmation.matching.run_id);
        expect(afterCancel.matching.summary.manually_confirmed).toBe(1);
        expect(afterCancel.matching.summary.total_aim).toBe(afterCancel.matching.summary.matched + afterCancel.matching.summary.needs_review + afterCancel.matching.summary.unmatched);
        expect(afterCancel.matching.summary.matched).toBe(afterCancel.matching.summary.automatically_matched + afterCancel.matching.summary.manually_confirmed);

        const measured = {
            body: await contrast(page, '.platform-body'),
            navigation: await contrast(page, '.platform-nav-link'),
            heading: await contrast(page, '.platform-hero h1'),
            muted: await contrast(page, '.platform-hero p:last-child'),
            ...statusContrasts,
            note: noteContrast,
        };
        for (const [component, result] of Object.entries(measured)) {
            expect(result.ratio, `${theme} ${component} contrast`).toBeGreaterThanOrEqual(4.5);
        }
        console.log(`B7_CONTRAST ${JSON.stringify({ theme, ratios: Object.fromEntries(Object.entries(measured).map(([component, result]) => [component, result.ratio])) })}`);

        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
        await page.locator('#matchingClassification').selectOption('matched');
        await expect(page.locator('#matchingBody')).toContainText('5J002');
    });

    test(`${theme} mode presents actual assignment-conflict feedback`, async ({ page }) => {
        await openCombinedWorkspace(page, theme, fixtures.assignmentConflicts);
        await extractAndMatch(page, 4);
        const loaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
        await page.locator('#matchingClassification').selectOption('needs_review');
        await loaded;
        await page.locator('#matchingBody tr').filter({ hasText: '5J321' }).getByRole('button', { name: 'View Details' }).click();
        await page.locator('input[name="reviewCandidate"]').check();
        await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
        await page.locator('#acceptanceConfirmSubmit').click();
        await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
        await page.locator('#matchingBody tr').filter({ hasText: '5J322' }).getByRole('button', { name: 'View Details' }).click();
        await expect(page.locator('#matchingInspector')).toContainText('Another matched record already uses this nonblank FlightLogNo.');
        await expect(page.locator('input[name="reviewCandidate"]')).toBeDisabled();
        await expect(page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' })).toBeDisabled();
        await screenshot(page, `${theme}-assignment-conflict.png`);
    });
}

test('theme switching preserves mapping, dataset, matching, selection, note, counters, and audit state', async ({ page }) => {
    await openCombinedWorkspace(page, 'light');
    const workbookId = (await workspace(page)).workbooks.combined.id;
    const mappedValues = await page.locator('.mapping-table .select-control').evaluateAll(elements => elements.map(element => element.value));
    await setTheme(page, 'dark');
    expect((await workspace(page)).workbooks.combined.id).toBe(workbookId);
    expect(await page.locator('.mapping-table .select-control').evaluateAll(elements => elements.map(element => element.value))).toEqual(mappedValues);

    await extractAndMatch(page);
    const matchedWorkspace = await workspace(page);
    await openNeedsReview(page);
    await page.locator('input[name="reviewCandidate"]').nth(1).check();
    await page.locator('#matchingInspector textarea').fill('Theme switch must preserve this note');
    const selectedValue = await page.locator('input[name="reviewCandidate"]:checked').inputValue();
    await setTheme(page, 'light');
    expect((await workspace(page)).dataset.id).toBe(matchedWorkspace.dataset.id);
    expect((await workspace(page)).matching.run_id).toBe(matchedWorkspace.matching.run_id);
    await expect(page.locator('input[name="reviewCandidate"]:checked')).toHaveValue(selectedValue);
    await expect(page.locator('#matchingInspector textarea')).toHaveValue('Theme switch must preserve this note');

    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeVisible();
    await expect(page.locator('#themeToggle')).toBeVisible();
    await expect(page.locator('#acceptanceConfirmDialog')).toHaveJSProperty('open', true);
    await page.locator('#acceptanceConfirmSubmit').click();
    const confirmed = await workspace(page);
    expect(confirmed.matching.summary.manually_confirmed).toBe(1);
    await setTheme(page, 'dark');
    const switched = await workspace(page);
    expect(switched.matching.run_id).toBe(confirmed.matching.run_id);
    expect(switched.matching.summary).toEqual(confirmed.matching.summary);

    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    const refreshed = await workspace(page);
    expect(refreshed.matching.summary).toEqual(confirmed.matching.summary);
    expect(refreshed.matching.manual_confirmation_count).toBe(1);
});

test('theme persists independently in light and dark mode without storing workspace data', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await setTheme(page, 'light');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    await setTheme(page, 'dark');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    const storage = await page.evaluate(() => ({ ...localStorage }));
    expect(storage).toEqual({ 'wom-theme': 'dark' });
});
