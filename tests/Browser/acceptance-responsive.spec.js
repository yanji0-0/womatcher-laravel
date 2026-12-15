import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, unlinkSync } from 'node:fs';
import { resolve } from 'node:path';

const fixtures = JSON.parse(execFileSync('php', ['tests/Browser/generate-acceptance-fixtures.php'], { encoding: 'utf8' }));
const artifactDirectory = resolve('test-results/b8');

mkdirSync(artifactDirectory, { recursive: true });

test.afterAll(() => Object.values(fixtures).forEach(path => {
    if (existsSync(path)) unlinkSync(path);
}));

async function signIn(page) {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('browser-admin@example.test');
    await page.getByLabel('Password', { exact: true }).fill('Browser-Test-Only-Password-123!');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL('/');
}

async function openMappedWorkspace(page) {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixtures.combined);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
}

async function assertNoPageOverflow(page) {
    const geometry = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(geometry.scroll, `document width ${geometry.scroll} should fit viewport ${geometry.client}`).toBeLessThanOrEqual(geometry.client + 1);
}

async function assertInternalTableOverflow(page, selector) {
    const container = page.locator(selector).first();
    const geometry = await container.evaluate(element => ({ client: element.clientWidth, scroll: element.scrollWidth }));
    expect(geometry.scroll).toBeGreaterThanOrEqual(geometry.client);
    expect(await container.evaluate(element => getComputedStyle(element).overflowX)).toMatch(/auto|scroll/);
}

async function screenshot(page, name) {
    await page.screenshot({ path: resolve(artifactDirectory, name), fullPage: true });
}

test('complete mobile Acceptance journey remains responsive and keyboard accessible', async ({ page }) => {
    test.setTimeout(180_000);
    await page.setViewportSize({ width: 390, height: 844 });
    await openMappedWorkspace(page);

    await expect(page.getByRole('navigation', { name: 'Matching tools' })).toBeVisible();
    await expect(page.locator('#themeToggle')).toHaveAccessibleName(/Switch to/);
    await expect(page.locator('.account-identity')).toHaveAccessibleName(/Account options/);
    await expect(page.locator('#combinedWorkbook')).toHaveAccessibleName('Choose combined workbook');
    await expect(page.locator('.worksheet-select').first()).toHaveAccessibleName('Worksheet');
    await expect(page.locator('.header-row-input').first()).toHaveAccessibleName('Header row');
    await assertNoPageOverflow(page);
    await assertInternalTableOverflow(page, '.mapping-table-wrap');
    await screenshot(page, 'mobile-upload-mapping.png');

    await page.locator('#validateMappingBtn').focus();
    await expect(page.locator('#validateMappingBtn')).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#mappingStatus')).toContainText('validated');
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await assertInternalTableOverflow(page, '.dataset-table-wrap');
    await page.getByRole('button', { name: 'Inspect' }).first().click();
    await expect(page.locator('#recordInspector')).toContainText('Original values');
    await page.locator('#recordInspector').getByRole('button', { name: 'Close' }).click();
    await page.getByRole('button', { name: 'ETL' }).click();
    await page.getByRole('button', { name: 'Inspect' }).first().click();
    await expect(page.locator('#recordInspector')).toContainText('Normalized values');
    await page.locator('#recordInspector').getByRole('button', { name: 'Close' }).click();

    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review1');
    await assertNoPageOverflow(page);
    await assertInternalTableOverflow(page, '#matchingWorkspace .dataset-table-wrap');

    await page.setViewportSize({ width: 1440, height: 900 });
    await screenshot(page, 'desktop-matching-results.png');
    await assertNoPageOverflow(page);
    await page.setViewportSize({ width: 768, height: 1024 });
    await screenshot(page, 'tablet-matching-results.png');
    await assertNoPageOverflow(page);
    await page.setViewportSize({ width: 1280, height: 800 });
    await assertNoPageOverflow(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await screenshot(page, 'mobile-matching-results.png');

    const needsReviewResponse = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewResponse;
    await page.locator('#matchingBody').getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Eligible ETL candidates (2)');
    const candidate = page.locator('input[name="reviewCandidate"]').nth(1);
    await candidate.focus();
    await page.keyboard.press('Space');
    await expect(candidate).toBeChecked();
    await page.locator('#matchingInspector textarea').fill('Mobile keyboard confirmation note with a deliberately long but readable value.');
    await screenshot(page, 'mobile-candidate-comparison.png');

    await page.locator('#themeToggle').focus();
    await expect(page.locator('#themeToggle')).toBeFocused();
    await screenshot(page, 'visible-keyboard-focus.png');
    await page.keyboard.press('Enter');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await screenshot(page, 'mobile-dark-mode-review.png');

    const beforeCancel = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    const trigger = page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' });
    await trigger.click();
    const confirmation = page.getByRole('dialog', { name: 'Confirm Acceptance Match' });
    await expect(confirmation).toBeVisible();
    await expect(confirmation).toContainText('COMBINED REVIEW B');
    await expect(confirmation.locator(':focus')).toBeVisible();
    await screenshot(page, 'mobile-confirmation-dialog.png');
    await page.setViewportSize({ width: 360, height: 800 });
    await assertNoPageOverflow(page);
    await screenshot(page, 'small-mobile-confirmation-dialog.png');
    for (let index = 0; index < 5; index++) {
        await page.keyboard.press('Tab');
        expect(await page.evaluate(() => document.activeElement?.closest('dialog')?.id)).toBe('acceptanceConfirmDialog');
    }
    await page.keyboard.press('Escape');
    await expect(confirmation).toBeHidden();
    await expect(trigger).toBeFocused();
    const afterCancel = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(afterCancel.workspace.matching.summary).toEqual(beforeCancel.workspace.matching.summary);

    await page.setViewportSize({ width: 390, height: 844 });
    await trigger.click();
    await page.locator('#acceptanceConfirmSubmit').focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    await page.locator('#matchingClassification').selectOption('matched');
    await page.locator('#matchingSearch').fill('5J002');
    await page.locator('#matchingBody tr').filter({ hasText: '5J002' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('COMBINED REVIEW B');
    await expect(page.locator('#matchingInspector')).toContainText('0000458');
    await expect(page.locator('#matchingInspector')).toContainText('Browser Test Administrator');

    const restart = page.locator('#rerunMatchingBtn');
    await restart.click();
    const destructive = page.getByRole('dialog', { name: 'Existing manual confirmations will be removed' });
    await expect(destructive).toContainText('1 manual confirmation(s) will be removed');
    await screenshot(page, 'mobile-destructive-warning.png');
    for (let index = 0; index < 4; index++) {
        await page.keyboard.press('Tab');
        expect(await page.evaluate(() => document.activeElement?.closest('dialog')?.id)).toBe('acceptanceDestructiveDialog');
    }
    await page.keyboard.press('Escape');
    await expect(destructive).toBeHidden();
    await expect(restart).toBeFocused();

    const targetSizes = await page.locator('#themeToggle, #rerunMatchingBtn, .action-link').evaluateAll(elements => elements.filter(element => element.offsetParent !== null).map(element => ({ width: element.getBoundingClientRect().width, height: element.getBoundingClientRect().height })));
    for (const size of targetSizes) {
        expect(size.width).toBeGreaterThanOrEqual(24);
        expect(size.height).toBeGreaterThanOrEqual(24);
    }
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    await assertNoPageOverflow(page);
});

test('narrow reflow keeps long content and loading communication accessible', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 800 });
    await signIn(page);
    await page.route('**/acceptance-matcher/workspace', async route => {
        await new Promise(resolve => setTimeout(resolve, 300));
        await route.continue();
    });
    const navigation = page.goto('/acceptance-matcher');
    await expect(page.locator('#workspaceBootstrapStatus')).toContainText('Loading');
    await navigation;
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
    await page.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
    await assertNoPageOverflow(page);
    await expect(page.getByRole('navigation', { name: 'Matching tools' })).toBeVisible();
});
