import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { unlinkSync } from 'node:fs';

const fixtures = JSON.parse(execFileSync('php', ['tests/Browser/generate-acceptance-fixtures.php'], { encoding: 'utf8' }));

test.setTimeout(120_000);

test.afterAll(() => Object.values(fixtures).forEach(path => unlinkSync(path)));

async function signIn(page) {
    await page.goto('/login');
    await page.getByLabel('Email address').fill('browser-admin@example.test');
    await page.getByLabel('Password', { exact: true }).fill('Browser-Test-Only-Password-123!');
    await page.getByRole('button', { name: 'Sign in' }).click();
    await expect(page).toHaveURL('/');
}

async function waitForWorkspaceBootstrap(page) {
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
}

async function openPaginatedCandidateWorkspace(page) {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(page);
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixtures.paginatedCandidates);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await expect(page.locator('#mappingStatus')).toContainText('Upload and column mapping validated.');
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    const needsReviewLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewLoaded;
    await expect(page.locator('#matchingBody')).toContainText('5J100');
}

async function openConflictWorkspace(page) {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(page);
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixtures.assignmentConflicts);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingSummary')).toContainText('Automatic2');
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review4');
    const needsReviewLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewLoaded;
}

async function confirmConflictMatch(page, flightNumber = '5J321') {
    await page.locator('#matchingBody tr').filter({ hasText: flightNumber }).first().getByRole('button', { name: 'View Details' }).click();
    await page.locator('input[name="reviewCandidate"]:enabled').first().check();
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await page.locator('#acceptanceConfirmSubmit').click();
}

test('navigates between matching tools and switches the acceptance source mode', async ({ page }) => {
    await signIn(page);

    await page.getByRole('link', { name: 'Overview', exact: true }).click();
    await expect(page).toHaveURL('/dashboard');
    await expect(page.getByRole('heading', { name: 'Choose a matching workspace' })).toBeVisible();

    await page.getByRole('link', { name: 'Open Acceptance Matcher' }).click();
    await expect(page).toHaveURL('/acceptance-matcher');
    await expect(page.getByRole('heading', { name: 'Match AIM and ETL flight records' })).toBeVisible();
    await expect(page.locator('[data-acceptance-panel="separate"]')).toBeVisible();
    await expect(page.locator('[data-acceptance-panel="workbook"]')).toBeHidden();

    await page.getByLabel('Single workbook').check();
    await expect(page.locator('[data-acceptance-panel="separate"]')).toBeHidden();
    await expect(page.locator('[data-acceptance-panel="workbook"]')).toBeVisible();
    await expect(page.locator('#combinedWorkbook')).toBeAttached();
});

test('uploads separate AIM and ETL workbooks and validates automatic mappings', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(page);
    await page.locator('#aimWorkbook').setInputFiles(fixtures.aim);
    await expect(page.locator('[data-upload-feedback="aim"]')).toContainText('worksheet(s) discovered');
    await page.locator('#etlWorkbook').setInputFiles(fixtures.etl);
    await expect(page.locator('[data-upload-feedback="etl"]')).toContainText('worksheet(s) discovered');
    await expect(page.locator('#mappingWorkspace')).toBeVisible();
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await expect(page.locator('#mappingStatus')).toContainText('Upload and column mapping validated.');
    await expect(page.locator('.raw-sample')).toHaveCount(2);

    await expect(page.locator('#extractDatasetBtn')).toBeVisible();
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await expect(page.locator('#datasetSummary')).toContainText('AIM');
    await expect(page.locator('#datasetSummary')).toContainText('ETL');
    await expect(page.locator('#datasetBody tr')).toHaveCount(2);
    await page.getByRole('button', { name: 'Inspect' }).first().click();
    await expect(page.locator('#recordInspector')).toContainText('Original values');
    await expect(page.locator('#recordInspector')).toContainText('Normalized values');

    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    await expect(page.locator('#matchingSummary')).toContainText('Matched');
    await expect(page.locator('#matchingBody')).toContainText('5J001');
    await expect(page.locator('#matchingBody')).toContainText('matched');
    await page.getByRole('button', { name: 'View Details' }).first().click();
    await expect(page.locator('#matchingInspector')).toContainText('exact_match');
    await expect(page.locator('#matchingInspector')).toContainText('Eligible ETL candidates');

    await page.locator('#matchingInspector').getByRole('button', { name: 'Close' }).click();
    await page.locator('#matchingClassification').selectOption('needs_review');
    await expect(page.locator('#matchingBody')).toContainText('5J002');
    await page.getByRole('button', { name: 'View Details' }).last().click();
    await page.locator('input[name="reviewCandidate"]').first().check();
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeVisible();
    await expect(page.locator('#acceptanceConfirmDialog')).toContainText('SYNTHETIC REVIEWER');
    await page.locator('#acceptanceConfirmDialog').getByRole('button', { name: 'Cancel' }).last().click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeHidden();
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await page.locator('#acceptanceConfirmSubmit').click();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed');
    await expect(page.locator('#matchingSummary')).toContainText('1');
});

test('completes combined-workbook matching and persists a cancelled-then-confirmed manual review', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(page);
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixtures.combined);
    await expect(page.locator('[data-upload-feedback="combined"]')).toContainText('2 worksheet(s) discovered');
    await expect(page.locator('#mappingWorkspace')).toBeVisible();
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await expect(page.locator('[data-source-role="aim"] .worksheet-select')).toHaveValue('sheet-0');
    await expect(page.locator('[data-source-role="aim"] .header-row-input')).toHaveValue('3');
    await expect(page.locator('[data-source-role="etl"] .worksheet-select')).toHaveValue('sheet-1');
    await expect(page.locator('[data-source-role="etl"] .header-row-input')).toHaveValue('1');

    await page.locator('#validateMappingBtn').click();
    await expect(page.locator('#mappingStatus')).toContainText('Upload and column mapping validated.');
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await expect(page.locator('#datasetSummary')).toContainText('4 records');
    await expect(page.locator('#datasetBody')).toContainText('5J001');
    const etlRecordsLoaded = page.waitForResponse(response => response.url().includes('/records?role=etl'));
    await page.getByRole('button', { name: 'ETL', exact: true }).click();
    await etlRecordsLoaded;
    await expect(page.locator('[data-dataset-role="etl"]')).toHaveClass(/is-active/);
    await expect(page.locator('#datasetBody')).toContainText('5J002');
    await page.getByRole('button', { name: 'Inspect' }).first().click();
    await expect(page.locator('#recordInspector')).toContainText('flight_log_number');
    await page.locator('#recordInspector').getByRole('button', { name: 'Close' }).click();

    await page.getByRole('button', { name: 'Run Matching' }).click();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    await expect(page.locator('#matchingSummary')).toContainText('Total AIM4');
    await expect(page.locator('#matchingSummary')).toContainText('Matched2');
    await expect(page.locator('#matchingSummary')).toContainText('Automatic2');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed0');
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review1');
    await expect(page.locator('#matchingSummary')).toContainText('Unmatched1');

    const needsReviewLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewLoaded;
    await expect(page.locator('#matchingBody')).toContainText('5J002');
    await page.locator('#matchingBody').getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Eligible ETL candidates (2)');
    await expect(page.locator('#matchingInspector')).toContainText('COMBINED REVIEW A');
    await page.locator('input[name="reviewCandidate"]').first().check();
    await page.locator('#matchingInspector textarea').fill('Combined workbook browser confirmation');
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeVisible();
    await expect(page.locator('#acceptanceConfirmDialog')).toContainText('0000457');
    await page.locator('#acceptanceConfirmDialog').getByRole('button', { name: 'Cancel' }).last().click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeHidden();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed0');
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review1');

    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await page.locator('#acceptanceConfirmSubmit').click();
    await expect(page.locator('#matchingSummary')).toContainText('Matched3');
    await expect(page.locator('#matchingSummary')).toContainText('Automatic2');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review0');
    await expect(page.locator('#matchingSummary')).toContainText('Unmatched1');

    const matchedLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=matched'));
    await page.locator('#matchingClassification').selectOption('matched');
    await matchedLoaded;
    const matchingSearchLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('search=5J002'));
    await page.locator('#matchingSearch').fill('5J002');
    await matchingSearchLoaded;
    await expect(page.locator('#matchingBody')).toContainText('0000457');
    await page.locator('#matchingBody tr').filter({ hasText: '5J002' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Manual confirmation provenance');
    await expect(page.locator('#matchingInspector')).toContainText('Browser Test Administrator');
    await expect(page.locator('#matchingInspector')).toContainText('Combined workbook browser confirmation');
    await expect(page.locator('#matchingInspector')).toContainText('0000457');

    const exportDownload = page.waitForEvent('download');
    await page.getByRole('button', { name: 'Export Excel' }).click();
    const download = await exportDownload;
    expect(download.suggestedFilename()).toBe('acceptance-matches.xlsx');
    await expect(page.locator('#mappingStatus')).toContainText('Acceptance Excel export downloaded.');
});

test('retains the stable selected ETL candidate and reviewer note across candidate pages', async ({ page }) => {
    await openPaginatedCandidateWorkspace(page);
    await page.locator('#matchingBody tr').filter({ hasText: '5J100' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Eligible ETL candidates (30)');
    await expect(page.locator('#matchingInspector')).toContainText('Candidate page 1 of 2');

    await page.locator('input[name="reviewCandidate"]').first().check();
    await expect(page.locator('.selected-candidate-summary')).toContainText('ETL row 2');
    await page.locator('#matchingInspector textarea').fill('Persist this exact page-one candidate');
    const secondCandidatePageLoaded = page.waitForResponse(response => response.url().includes('/candidates?page=2'));
    await page.locator('#matchingInspector').getByRole('button', { name: 'Next' }).click();
    await secondCandidatePageLoaded;
    await expect(page.locator('#matchingInspector')).toContainText('Candidate page 2 of 2');
    await expect(page.locator('.selected-candidate-summary')).toContainText('ETL row 2');
    await expect(page.locator('#matchingInspector textarea')).toHaveValue('Persist this exact page-one candidate');
    await expect(page.locator('input[name="reviewCandidate"]')).toHaveCount(5);

    const firstCandidatePageLoaded = page.waitForResponse(response => response.url().includes('/candidates?page=1'));
    await page.locator('#matchingInspector').getByRole('button', { name: 'Previous' }).click();
    await firstCandidatePageLoaded;
    await expect(page.locator('input[name="reviewCandidate"]').first()).toBeChecked();
    const candidatePageReloaded = page.waitForResponse(response => response.url().includes('/candidates?page=2'));
    await page.locator('#matchingInspector').getByRole('button', { name: 'Next' }).click();
    await candidatePageReloaded;

    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await expect(page.locator('#acceptanceConfirmDialog')).toContainText('PAGINATION USER 01');
    await expect(page.locator('#acceptanceConfirmDialog')).toContainText('0005001');
    await expect(page.locator('#acceptanceConfirmDialog')).toContainText('Source row2');
    await page.locator('#acceptanceConfirmSubmit').click();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');

    const matchedLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=matched'));
    await page.locator('#matchingClassification').selectOption('matched');
    await matchedLoaded;
    await expect(page.locator('#matchingBody')).toContainText('PAGINATION USER 01');
    await expect(page.locator('#matchingBody')).toContainText('0005001');
});

test('clears candidate selection explicitly and when switching AIM results', async ({ page }) => {
    await openPaginatedCandidateWorkspace(page);
    await page.locator('#matchingBody tr').filter({ hasText: '5J100' }).getByRole('button', { name: 'View Details' }).click();
    await page.locator('input[name="reviewCandidate"]').first().check();
    await expect(page.locator('.selected-candidate-summary')).toContainText('ETL row 2');
    await page.locator('.selected-candidate-summary').getByRole('button', { name: 'Clear' }).click();
    await expect(page.locator('.selected-candidate-summary')).toHaveText('No candidate selected.');
    await expect(page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' })).toBeDisabled();

    await page.locator('#matchingInspector').getByRole('button', { name: 'Close' }).click();
    await page.locator('#matchingBody tr').filter({ hasText: '5J100' }).getByRole('button', { name: 'View Details' }).click();
    await page.locator('input[name="reviewCandidate"]').first().check();
    await expect(page.locator('.selected-candidate-summary')).toContainText('ETL row 2');
    await page.locator('#matchingInspector').getByRole('button', { name: 'Close' }).click();
    await page.locator('#matchingBody tr').filter({ hasText: '5J200' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('.selected-candidate-summary')).toHaveText('No candidate selected.');
    await expect(page.locator('#matchingInspector textarea')).toHaveValue('');
});

test('restores combined mapping, extraction, matching, and manual confirmation after refresh', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
    await page.getByLabel('Single workbook').check();
    await page.locator('#combinedWorkbook').setInputFiles(fixtures.combined);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await expect(page.locator('#mappingStatus')).toContainText('validated');

    await page.reload();
    await expect(page.locator('#workspaceBootstrapStatus')).toContainText('restored');
    await expect(page.getByLabel('Single workbook')).toBeChecked();
    await expect(page.locator('[data-upload-feedback="combined"]')).toContainText('restored from the server');
    await expect(page.locator('[data-source-role="aim"] .header-row-input')).toHaveValue('3');
    await expect(page.locator('[data-source-role="etl"] .header-row-input')).toHaveValue('1');
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await expect(page.locator('#extractDatasetBtn')).toBeVisible();

    const extractionResponse = page.waitForResponse(response => response.url().endsWith('/acceptance-matcher/datasets') && response.request().method() === 'POST');
    await page.locator('#extractDatasetBtn').click();
    const datasetId = (await (await extractionResponse).json()).dataset.id;
    await page.reload();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await expect(page.locator('#datasetSummary')).toContainText('4 records');
    await expect(page.locator('#datasetBody')).toContainText('5J001');
    expect((await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()))).workspace.dataset.id).toBe(datasetId);

    const matchingResponse = page.waitForResponse(response => response.url().endsWith(`/datasets/${datasetId}/match`) && response.request().method() === 'POST');
    await page.getByRole('button', { name: 'Run Matching' }).click();
    const runId = (await (await matchingResponse).json()).matching.run_id;
    await page.reload();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    await expect(page.locator('#matchingSummary')).toContainText('Needs Review1');
    expect((await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()))).workspace.matching.run_id).toBe(runId);

    const needsReviewLoaded = page.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await page.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewLoaded;
    const detailResponse = page.waitForResponse(response => /\/matches\/[^/?]+$/.test(new URL(response.url()).pathname));
    await page.locator('#matchingBody').getByRole('button', { name: 'View Details' }).click();
    const resultId = (await (await detailResponse).json()).result.result_id;
    await page.locator('input[name="reviewCandidate"]').first().check();
    await page.locator('#matchingInspector textarea').fill('Refresh-safe browser confirmation');
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await page.locator('#acceptanceConfirmSubmit').click();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    const historyBefore = await page.evaluate(({ datasetId, resultId }) => fetch(`/acceptance-matcher/datasets/${datasetId}/matches/${resultId}/history`, { headers: { Accept: 'application/json' } }).then(response => response.json()), { datasetId, resultId });

    await page.reload();
    await expect(page.locator('#matchingSummary')).toContainText('Matched3');
    await expect(page.locator('#matchingSummary')).toContainText('Automatic2');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    await page.locator('#matchingClassification').selectOption('matched');
    await page.locator('#matchingSearch').fill('5J002');
    await expect(page.locator('#matchingBody')).toContainText('0000457');
    await page.locator('#matchingBody tr').filter({ hasText: '5J002' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Browser Test Administrator');
    await expect(page.locator('#matchingInspector')).toContainText('Refresh-safe browser confirmation');
    const historyAfter = await page.evaluate(({ datasetId, resultId }) => fetch(`/acceptance-matcher/datasets/${datasetId}/matches/${resultId}/history`, { headers: { Accept: 'application/json' } }).then(response => response.json()), { datasetId, resultId });
    expect(historyAfter.history).toEqual(historyBefore.history);
    expect(historyAfter.history).toHaveLength(1);
});

test('restores separate-workbook mapping and dataset preview after refresh', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await expect(page.locator('#workspaceBootstrapStatus')).not.toContainText('Loading');
    await page.locator('#aimWorkbook').setInputFiles(fixtures.aim);
    await page.locator('#etlWorkbook').setInputFiles(fixtures.etl);
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await page.locator('#validateMappingBtn').click();
    await page.locator('#extractDatasetBtn').click();
    await expect(page.locator('#datasetWorkspace')).toBeVisible();

    await page.reload();
    await expect(page.getByLabel('Two separate files')).toBeChecked();
    await expect(page.locator('[data-upload-feedback="aim"]')).toContainText('restored from the server');
    await expect(page.locator('[data-upload-feedback="etl"]')).toContainText('restored from the server');
    await expect(page.locator('#mappingCompletion')).toHaveText('8 / 8 mapped');
    await expect(page.locator('#datasetWorkspace')).toBeVisible();
    await expect(page.locator('#datasetBody')).toContainText('5J001');
});

test('does not republish obsolete results when bootstrap reports invalidation recovery', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await page.route('**/acceptance-matcher/workspace', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, workspace: { workspace_id: 'acceptance:test', stage: 'empty', upload_mode: 'separate', workbooks: {}, configuration: null, mapping_validated: false, dataset: null, matching: null, recovery: { code: 'dataset_unavailable', message: 'The previous temporary dataset expired or is unavailable. Extract the validated workbooks again.' } } }) }));

    await page.reload();
    await expect(page.locator('#workspaceBootstrapStatus')).toContainText('expired or is unavailable');
    await expect(page.locator('#datasetWorkspace')).toBeHidden();
    await expect(page.locator('#matchingWorkspace')).toBeHidden();
    await expect(page.locator('#matchingInspector')).toBeHidden();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeHidden();
});

test('restores V1 workspaces as controlled-rerun only', async ({ page }) => {
    await signIn(page);
    await page.goto('/acceptance-matcher');
    await page.route('**/acceptance-matcher/workspace', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, workspace: { workspace_id: 'acceptance:1', stage: 'matched', upload_mode: 'workbook', workbooks: {}, configuration: null, mapping_validated: false, dataset: { id: 'v1-dataset', source_revision: 'source-v1', summaries: { aim: { total: 1, valid: 1, warning: 0, invalid: 0, blank_rows: 0 }, etl: { total: 1, valid: 1, warning: 0, invalid: 0, blank_rows: 0 } } }, matching: { run_id: '11111111-1111-4111-8111-111111111111', rule_version: 'acceptance-matching-v1', duration_ms: 10, policy_compatible: false, requires_rerun: true, has_manual_confirmations: true, manual_confirmation_count: 1, review_state_revision: 'review-v1', summary: { total_aim: 1, total_etl: 1, matched: 1, automatically_matched: 0, manually_confirmed: 1, needs_review: 0, unmatched: 0 } }, recovery: null } }) }));
    await page.route('**/acceptance-matcher/datasets/v1-dataset/records?*', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ ok: true, records: { data: [], page: 1, last_page: 1, total: 0 } }) }));

    await page.reload();
    await expect(page.locator('#matchingWorkspace')).toBeVisible();
    await expect(page.locator('#matchingRunStatus')).toContainText('acceptance-matching-v1');
    await expect(page.locator('#mappingStatus')).toContainText('Restart matching to apply Flight Number and Aircraft policy V2.');
    await expect(page.locator('#matchingBody')).toContainText('Restart matching before viewing, confirming, or exporting results.');
    await expect(page.locator('#acceptanceExportBtn')).toBeDisabled();
});

test('rejects stale physical-record assignment across two real pages and refreshes availability', async ({ page, context }) => {
    await openConflictWorkspace(page);
    const sharedRows = page.locator('#matchingBody tr').filter({ hasText: '5J310' });
    const firstDetailResponse = page.waitForResponse(response => /\/matches\/[^/?]+$/.test(new URL(response.url()).pathname));
    await sharedRows.first().getByRole('button', { name: 'View Details' }).click();
    const firstResultId = (await (await firstDetailResponse).json()).result.result_id;
    await page.locator('input[name="reviewCandidate"]').check();
    await page.locator('#matchingInspector textarea').fill('Stale page must not overwrite');
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await expect(page.locator('#acceptanceConfirmDialog')).toBeVisible();

    const competingPage = await context.newPage();
    await competingPage.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(competingPage);
    const competingNeedsReviewLoaded = competingPage.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await competingPage.locator('#matchingClassification').selectOption('needs_review');
    await competingNeedsReviewLoaded;
    const competingRows = competingPage.locator('#matchingBody tr').filter({ hasText: '5J310' });
    const secondDetailResponse = competingPage.waitForResponse(response => /\/matches\/[^/?]+$/.test(new URL(response.url()).pathname));
    await competingRows.nth(1).getByRole('button', { name: 'View Details' }).click();
    const secondResultId = (await (await secondDetailResponse).json()).result.result_id;
    await competingPage.locator('input[name="reviewCandidate"]').check();
    await competingPage.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    const successfulConfirmation = competingPage.waitForResponse(response => response.url().endsWith('/confirm') && response.request().method() === 'POST');
    await competingPage.locator('#acceptanceConfirmSubmit').click();
    expect((await successfulConfirmation).status()).toBe(200);
    await expect(competingPage.locator('#matchingSummary')).toContainText('Manually Confirmed1');

    const rejectedConfirmation = page.waitForResponse(response => response.url().endsWith('/confirm') && response.request().method() === 'POST');
    await page.locator('#acceptanceConfirmSubmit').click();
    const rejected = await rejectedConfirmation;
    expect(rejected.status()).toBe(409);
    expect((await rejected.json()).reason).toBe('etl_record_already_assigned');
    await expect(page.locator('#acceptanceConfirmError')).toContainText('already been assigned to another AIM record');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    await expect(page.locator('.selected-candidate-summary')).toContainText('Selection unavailable');
    await expect(page.locator('.selected-candidate-summary')).toContainText('already been assigned to another AIM record');
    await expect(page.locator('input[name="reviewCandidate"]')).toBeDisabled();
    await expect(page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' })).toBeDisabled();
    await expect(page.locator('#matchingInspector textarea')).toHaveValue('Stale page must not overwrite');

    const workspace = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    const histories = await page.evaluate(({ datasetId, firstResultId, secondResultId }) => Promise.all([firstResultId, secondResultId].map(resultId => fetch(`/acceptance-matcher/datasets/${datasetId}/matches/${resultId}/history`, { headers: { Accept: 'application/json' } }).then(response => response.json()))), { datasetId: workspace.workspace.dataset.id, firstResultId, secondResultId });
    expect(histories[0].history).toHaveLength(0);
    expect(histories[1].history).toHaveLength(1);
    expect(workspace.workspace.matching.summary.matched).toBe(3);
    expect(workspace.workspace.matching.summary.needs_review).toBe(3);
    await competingPage.close();
});

test('distinguishes duplicate FlightLogNo conflicts while blank values remain available', async ({ page }) => {
    await openConflictWorkspace(page);
    await page.locator('#matchingBody tr').filter({ hasText: '5J321' }).getByRole('button', { name: 'View Details' }).click();
    await page.locator('input[name="reviewCandidate"]').check();
    await page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' }).click();
    await page.locator('#acceptanceConfirmSubmit').click();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');

    await page.locator('#matchingBody tr').filter({ hasText: '5J322' }).getByRole('button', { name: 'View Details' }).click();
    await expect(page.locator('#matchingInspector')).toContainText('Another matched record already uses this nonblank FlightLogNo.');
    await expect(page.locator('input[name="reviewCandidate"]')).toBeDisabled();
    await expect(page.locator('#matchingInspector').getByRole('button', { name: 'Confirm Match' })).toBeDisabled();
    await page.locator('#matchingInspector').getByRole('button', { name: 'Close' }).click();

    const workspace = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(workspace.workspace.matching.summary.total_aim).toBe(6);
    expect(workspace.workspace.matching.summary.matched).toBe(3);
    expect(workspace.workspace.matching.summary.automatically_matched).toBe(2);
    expect(workspace.workspace.matching.summary.manually_confirmed).toBe(1);
    expect(workspace.workspace.matching.summary.needs_review).toBe(3);
});

test('warns before rerunning reviewed matching and preserves state when cancelled', async ({ page }) => {
    await openConflictWorkspace(page);
    await confirmConflictMatch(page);
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    const before = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));

    await page.locator('#rerunMatchingBtn').click();
    const dialog = page.locator('#acceptanceDestructiveDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('Existing manual confirmations will be removed');
    await expect(dialog).toContainText('Rerun deterministic matching for the current dataset.');
    await expect(dialog).toContainText('1 manual confirmation');
    await dialog.getByRole('button', { name: 'Cancel' }).last().click();
    await expect(dialog).toBeHidden();

    const afterCancel = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(afterCancel.workspace.dataset.id).toBe(before.workspace.dataset.id);
    expect(afterCancel.workspace.matching.run_id).toBe(before.workspace.matching.run_id);
    expect(afterCancel.workspace.matching.review_state_revision).toBe(before.workspace.matching.review_state_revision);
    expect(afterCancel.workspace.matching.summary.manually_confirmed).toBe(1);

    await page.locator('#rerunMatchingBtn').click();
    const rerunResponse = page.waitForResponse(response => response.url().endsWith('/match') && response.request().method() === 'POST');
    await dialog.getByRole('button', { name: 'Continue' }).click();
    expect((await rerunResponse).status()).toBe(200);
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed0');
    const afterRerun = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(afterRerun.workspace.matching.run_id).not.toBe(before.workspace.matching.run_id);
    expect(afterRerun.workspace.matching.summary.manually_confirmed).toBe(0);

    await page.reload();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed0');
});

test('rejects a stale destructive acknowledgement across two real pages', async ({ page, context }) => {
    await openConflictWorkspace(page);
    await confirmConflictMatch(page, '5J321');
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');

    await page.locator('#rerunMatchingBtn').click();
    const dialog = page.locator('#acceptanceDestructiveDialog');
    await expect(dialog).toContainText('1 manual confirmation');

    const competingPage = await context.newPage();
    await competingPage.goto('/acceptance-matcher');
    await waitForWorkspaceBootstrap(competingPage);
    const needsReviewLoaded = competingPage.waitForResponse(response => response.url().includes('/matches?') && response.url().includes('classification=needs_review'));
    await competingPage.locator('#matchingClassification').selectOption('needs_review');
    await needsReviewLoaded;
    await confirmConflictMatch(competingPage, '5J310');
    await expect(competingPage.locator('#matchingSummary')).toContainText('Manually Confirmed2');

    const staleResponse = page.waitForResponse(response => response.url().endsWith('/match') && response.request().method() === 'POST');
    await dialog.getByRole('button', { name: 'Continue' }).click();
    expect((await staleResponse).status()).not.toBe(200);
    await expect(page.locator('#mappingStatus')).toContainText(/reviewed dataset changed|acknowledge/i);
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed2');

    await page.locator('#rerunMatchingBtn').click();
    await expect(dialog).toContainText(/2 manual confirmation\(s\)/);
    await dialog.getByRole('button', { name: 'Cancel' }).last().click();
    const restored = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(restored.workspace.matching.summary.manually_confirmed).toBe(2);
    await competingPage.close();
});

test('preserves the reviewed workspace when a replacement workbook is invalid', async ({ page }) => {
    await openConflictWorkspace(page);
    await confirmConflictMatch(page);
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
    const before = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));

    await page.locator('#combinedWorkbook').setInputFiles(fixtures.invalidReplacement);
    const dialog = page.locator('#acceptanceDestructiveDialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('Replace the current combined workbook.');
    await expect(dialog).toContainText('1 manual confirmation');
    const rejectedUpload = page.waitForResponse(response => response.url().endsWith('/workbooks') && response.request().method() === 'POST');
    await dialog.getByRole('button', { name: 'Continue' }).click();
    expect((await rejectedUpload).status()).toBe(422);
    await expect(page.locator('[data-upload-feedback="combined"]')).toContainText(/valid|workbook|xlsx/i);

    const after = await page.evaluate(() => fetch('/acceptance-matcher/workspace', { headers: { Accept: 'application/json' } }).then(response => response.json()));
    expect(after.workspace.workbooks.combined.id).toBe(before.workspace.workbooks.combined.id);
    expect(after.workspace.dataset.id).toBe(before.workspace.dataset.id);
    expect(after.workspace.matching.run_id).toBe(before.workspace.matching.run_id);
    expect(after.workspace.matching.summary.manually_confirmed).toBe(1);

    await page.reload();
    await expect(page.locator('#matchingSummary')).toContainText('Manually Confirmed1');
});

test('keeps acceptance navigation and source choices usable on mobile', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const page = await context.newPage();

    await signIn(page);
    await page.goto('/acceptance-matcher');

    await expect(page.getByRole('navigation', { name: 'Matching tools' })).toBeVisible();
    await expect(page.getByLabel('Two separate files')).toBeVisible();
    await expect(page.getByLabel('Single workbook')).toBeVisible();
    expect(await page.locator('body').evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

    await context.close();
});
