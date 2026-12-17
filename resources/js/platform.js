const themeToggle = document.querySelector('#themeToggle');
const themeLabel = document.querySelector('#themeLabel');

function setTheme(theme) {
    document.documentElement.dataset.theme = theme;
    localStorage.setItem('wom-theme', theme);

    if (! themeToggle || ! themeLabel) {
        return;
    }

    const isDark = theme === 'dark';
    themeToggle.setAttribute('aria-pressed', String(isDark));
    themeToggle.setAttribute('aria-label', isDark ? 'Switch to light mode' : 'Switch to dark mode');
    themeLabel.textContent = isDark ? 'Light' : 'Dark';
}

themeToggle?.addEventListener('click', () => {
    setTheme(document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark');
});

setTheme(document.documentElement.dataset.theme || 'light');

document.addEventListener('click', (event) => {
    document.querySelectorAll('.account-menu[open]').forEach((menu) => {
        if (! menu.contains(event.target)) {
            menu.removeAttribute('open');
        }
    });
});

function openAccessibleDialog(dialog) {
    const focusable = () => [...dialog.querySelectorAll('button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [href], [tabindex]:not([tabindex="-1"])')]
        .filter(element => element.offsetParent !== null);

    dialog.showModal();
    dialog.onkeydown = (event) => {
        if (event.key !== 'Tab') return;
        const controls = focusable();
        if (controls.length === 0) return;
        const first = controls[0];
        const last = controls[controls.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (! event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    };
    focusable()[0]?.focus();
}

const uploadModeInputs = document.querySelectorAll('input[name="acceptanceUploadMode"]');

function showUploadMode(mode) {
    document.querySelectorAll('[data-acceptance-panel]').forEach((panel) => {
        panel.hidden = panel.dataset.acceptancePanel !== mode;
    });

    document.querySelectorAll('.mode-option').forEach((option) => {
        option.classList.toggle('is-selected', option.querySelector('input')?.checked === true);
    });
}

uploadModeInputs.forEach((input) => {
    input.addEventListener('change', () => showUploadMode(input.value));
});

const selectedUploadMode = document.querySelector('input[name="acceptanceUploadMode"]:checked');

if (selectedUploadMode) {
    showUploadMode(selectedUploadMode.value);
}

const mappingWorkspace = document.querySelector('#mappingWorkspace');
const mappingSections = document.querySelector('#mappingSections');
const mappingStatus = document.querySelector('#mappingStatus');
const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
const acceptanceState = { mode: selectedUploadMode?.value || 'separate', workbooks: {}, suggestions: {}, sources: {}, validatedConfiguration: null };
const datasetState = { id: null, workspaceId: null, sourceRevision: null, role: 'aim', page: 1, generation: 0 };
const matchingState = { page: 1, runId: null, hasManualConfirmations: false, confirmationCount: 0, reviewStateRevision: null, reviewResultId: null, selectedCandidate: null, reviewerNote: '', inspectionGeneration: 0 };
const fieldDefinitions = {
    aim: { departure_date: 'Dep. Date', aircraft: 'A/C', flight_number: 'Flight' },
    etl: { acceptance_date: 'Acceptance Date', aircraft: 'Aircraft', flight_number: 'Flight Number', user_sign: 'User Sign', flight_log_number: 'FlightLogNo' },
};
const optionalAcceptanceFields = new Set(['aim.departure_date', 'etl.acceptance_date']);

const phaseBadge = document.querySelector('.acceptance-hero .phase-badge');
if (phaseBadge) phaseBadge.textContent = 'Phase 06 · Secure export';
const exportStep = document.querySelector('.workflow-steps li:last-child');
if (exportStep) {
    exportStep.classList.add('is-current');
    const status = exportStep.querySelector('small');
    if (status) status.textContent = 'Available';
}
document.querySelectorAll('.foundation-notice').forEach((notice) => {
    if (notice.textContent.includes('export is not available')) notice.innerHTML = '<strong>Phase 06:</strong> Matching remains deterministic. Excel export contains only automatic and successfully confirmed manual matches.';
});
const exportAction = document.querySelector('#acceptanceExportAction');
if (exportAction) document.querySelector('#matchingWorkspace')?.append(exportAction);
const acceptanceWorkspaceTabs = [...document.querySelectorAll('[data-acceptance-view]')];
const acceptanceRecordCountTab = document.querySelector('#acceptanceRecordCountTab');
const acceptanceMatchCountTab = document.querySelector('#acceptanceMatchCountTab');
const datasetSummary = document.querySelector('#datasetSummary');

function setAcceptanceWorkspaceTab(view) {
    acceptanceWorkspaceTabs.forEach(tab => {
        const active = tab.dataset.acceptanceView === view;
        tab.classList.toggle('is-active', active);
        if (active) tab.setAttribute('aria-current', 'page'); else tab.removeAttribute('aria-current');
    });
}

function updateAcceptanceRecordCount() {
    if (! acceptanceRecordCountTab || ! datasetSummary) return;
    acceptanceRecordCountTab.textContent = [...datasetSummary.querySelectorAll('article span')]
        .reduce((total, label) => total + Number.parseInt(label.textContent, 10), 0);
}

acceptanceWorkspaceTabs.forEach(tab => tab.addEventListener('click', () => {
    const target = tab.dataset.acceptanceView === 'records'
        ? document.querySelector('#datasetWorkspace')
        : tab.dataset.acceptanceView === 'matches'
            ? document.querySelector('#matchingWorkspace')
            : document.querySelector('#workspaceBootstrapStatus');
    if (! target || target.hidden) return;
    setAcceptanceWorkspaceTab(tab.dataset.acceptanceView);
    target.scrollIntoView({ behavior: 'smooth', block: 'start' });
}));

if (datasetSummary) new MutationObserver(updateAcceptanceRecordCount).observe(datasetSummary, { childList: true, subtree: true });
const datasetWorkspace = document.querySelector('#datasetWorkspace');
const matchingWorkspace = document.querySelector('#matchingWorkspace');
const workspaceVisibilityObserver = new MutationObserver(() => {
    if (matchingWorkspace && ! matchingWorkspace.hidden) setAcceptanceWorkspaceTab('matches');
    else if (datasetWorkspace && ! datasetWorkspace.hidden) setAcceptanceWorkspaceTab('records');
    else setAcceptanceWorkspaceTab('workspace');
});
if (datasetWorkspace) workspaceVisibilityObserver.observe(datasetWorkspace, { attributes: true, attributeFilter: ['hidden'] });
if (matchingWorkspace) workspaceVisibilityObserver.observe(matchingWorkspace, { attributes: true, attributeFilter: ['hidden'] });

function setWorkspaceControlsDisabled(disabled) {
    document.querySelectorAll('[data-workbook-input], input[name="acceptanceUploadMode"]').forEach(control => { control.disabled = disabled; });
}

setWorkspaceControlsDisabled(true);

function escapeHtml(value) {
    const element = document.createElement('span');
    element.textContent = String(value ?? '');
    return element.innerHTML;
}

async function request(url, options = {}) {
    const response = await fetch(url, { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrfToken, ...(options.headers || {}) }, ...options });
    const result = await response.json().catch(() => ({ ok: false, error: 'The server returned an invalid response.' }));
    const validationMessage = result.errors ? Object.values(result.errors).flat().find(Boolean) : null;
    if (! response.ok) throw Object.assign(new Error(result.error || validationMessage || result.message || 'The request failed.'), { result, status: response.status });
    return result;
}

function workbookForRole(role) {
    return acceptanceState.mode === 'workbook' ? acceptanceState.workbooks.combined : acceptanceState.workbooks[role];
}

async function inspectRole(role, worksheetId, headerRow = null) {
    const workbook = workbookForRole(role);
    if (! workbook || ! worksheetId) return;
    const body = { role, worksheet_id: worksheetId };
    if (headerRow) body.header_row = Number(headerRow);
    const result = await request(`/acceptance-matcher/workbooks/${workbook.id}/inspect`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
    acceptanceState.sources[role] = { workbook, ...result.inspection, mappings: { ...result.inspection.suggested_mappings } };
    renderMappings();
}

function sourceSection(role) {
    const source = acceptanceState.sources[role];
    if (! source) return '';
    const sheetOptions = source.workbook.worksheets.map(sheet => `<option value="${escapeHtml(sheet.id)}" ${sheet.id === source.worksheet.id ? 'selected' : ''}>${escapeHtml(sheet.name)} · ${sheet.rows} rows</option>`).join('');
    const columnOptions = field => `<option value="">Select a source column</option>${source.columns.map(column => `<option value="${escapeHtml(column.reference)}" ${source.mappings[field] === column.reference ? 'selected' : ''}>${escapeHtml(column.label)}</option>`).join('')}`;
    const sampleFor = reference => source.samples.map(row => row.values[reference]).find(value => value !== '') || '—';
    const mappingRows = Object.entries(fieldDefinitions[role]).map(([field, label]) => { const optional = optionalAcceptanceFields.has(`${role}.${field}`); return `<tr><th scope="row">${escapeHtml(label)} ${optional ? '<span>(informational)</span>' : '<span aria-label="required">*</span>'}</th><td><select class="select-control mapping-select" data-role="${role}" data-field="${field}">${columnOptions(field)}</select></td><td data-sample-for="${field}">${escapeHtml(sampleFor(source.mappings[field]))}</td><td>${source.ambiguous_mappings[field] ? 'Ambiguous' : (source.mappings[field] ? 'Mapped' : (optional ? 'Optional' : 'Required'))}</td></tr>`; }).join('');
    const sampleHeaders = source.columns.map(column => `<th>${escapeHtml(column.label)}</th>`).join('');
    const sampleRows = source.samples.map(row => `<tr><th>${row.row}</th>${source.columns.map(column => `<td>${escapeHtml(row.values[column.reference])}</td>`).join('')}</tr>`).join('');
    return `<article class="mapping-section" data-source-role="${role}"><div class="mapping-section-header"><div><p class="eyebrow">${role.toUpperCase()} source</p><h3>${escapeHtml(source.workbook.original_name)}</h3></div><span>${Object.values(source.mappings).filter(Boolean).length} / ${Object.keys(fieldDefinitions[role]).length} mapped</span></div><div class="mapping-controls"><label>Worksheet<select class="select-control worksheet-select" data-role="${role}">${sheetOptions}</select></label><label>Header row<input class="select-control header-row-input" data-role="${role}" type="number" min="1" max="250000" value="${source.header_row || ''}"></label></div><div class="mapping-table-wrap"><table class="mapping-table"><thead><tr><th>Field</th><th>Source column</th><th>Sample value</th><th>Status</th></tr></thead><tbody>${mappingRows}</tbody></table></div><details class="raw-sample"><summary>Raw worksheet sample (${source.samples.length} rows)</summary><div class="raw-sample-scroll"><table><thead><tr><th>Row</th>${sampleHeaders}</tr></thead><tbody>${sampleRows}</tbody></table></div></details></article>`;
}

function renderMappings() {
    if (! mappingSections) return;
    mappingSections.innerHTML = sourceSection('aim') + sourceSection('etl');
    const ready = acceptanceState.sources.aim && acceptanceState.sources.etl;
    mappingWorkspace.hidden = ! ready;
    const mapped = Object.values(acceptanceState.sources).reduce((total, source) => total + Object.values(source.mappings || {}).filter(Boolean).length, 0);
    const completion = document.querySelector('#mappingCompletion');
    if (completion) completion.textContent = `${mapped} / 8 mapped`;
    document.querySelectorAll('.worksheet-select').forEach(select => select.addEventListener('change', () => inspectRole(select.dataset.role, select.value).catch(showError)));
    document.querySelectorAll('.header-row-input').forEach(input => input.addEventListener('change', () => inspectRole(input.dataset.role, acceptanceState.sources[input.dataset.role].worksheet.id, input.value).catch(showError)));
    document.querySelectorAll('.mapping-select').forEach(select => select.addEventListener('change', () => { acceptanceState.sources[select.dataset.role].mappings[select.dataset.field] = select.value; renderMappings(); }));
}

function showError(error) {
    if (mappingStatus) { mappingStatus.hidden = false; mappingStatus.classList.add('is-error'); mappingStatus.textContent = error.message; }
}

function destructiveAcknowledgement(action, targetRevision = null) {
    return { action, workspace_id: datasetState.workspaceId, dataset_id: datasetState.id, run_id: matchingState.runId, source_revision: datasetState.sourceRevision, review_state_revision: matchingState.reviewStateRevision, ...(targetRevision ? { target_revision: targetRevision } : {}) };
}

function clearDerivedWorkspaceState() {
    datasetState.generation++;
    datasetState.id = null;
    datasetState.sourceRevision = null;
    matchingState.page = 1;
    matchingState.runId = null;
    matchingState.hasManualConfirmations = false;
    matchingState.confirmationCount = 0;
    matchingState.reviewStateRevision = null;
    matchingState.reviewResultId = null;
    matchingState.selectedCandidate = null;
    matchingState.reviewerNote = '';
    matchingState.inspectionGeneration++;
    document.querySelector('#datasetWorkspace').hidden = true;
    document.querySelector('#matchingWorkspace').hidden = true;
    document.querySelector('#recordInspector').hidden = true;
    document.querySelector('#matchingInspector').hidden = true;
    const confirmationDialog = document.querySelector('#acceptanceConfirmDialog');
    if (confirmationDialog.open) confirmationDialog.close();
}

function requestDestructiveApproval(action, operation, targetRevision = null) {
    if (! matchingState.hasManualConfirmations) return Promise.resolve(destructiveAcknowledgement(action, targetRevision));
    const acknowledgement = destructiveAcknowledgement(action, targetRevision);
    const dialog = document.querySelector('#acceptanceDestructiveDialog');
    const continueButton = document.querySelector('#acceptanceDestructiveContinue');
    const error = document.querySelector('#acceptanceDestructiveError');
    document.querySelector('#acceptanceDestructiveOperation').textContent = operation;
    document.querySelector('#acceptanceDestructiveCount').textContent = `${matchingState.confirmationCount} manual confirmation(s) will be removed.`;
    error.hidden = true;
    continueButton.disabled = false;
    openAccessibleDialog(dialog);

    return new Promise(resolve => {
        const finish = value => {
            continueButton.onclick = null;
            dialog.removeEventListener('close', cancelled);
            resolve(value);
        };
        const cancelled = () => finish(null);
        dialog.addEventListener('close', cancelled, { once: true });
        continueButton.onclick = () => {
            continueButton.disabled = true;
            dialog.removeEventListener('close', cancelled);
            dialog.close();
            finish(acknowledgement);
        };
    });
}

async function restoreValidatedConfiguration() {
    const configuration = acceptanceState.validatedConfiguration;
    if (! configuration) return;
    for (const role of ['aim', 'etl']) {
        const source = configuration[role];
        await inspectRole(role, source.worksheet_id, source.header_row);
        acceptanceState.sources[role].mappings = { ...source.columns };
    }
    renderMappings();
}

async function sha256(value) {
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(value));
    return Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2, '0')).join('');
}

async function uploadWorkbook(input) {
    const slot = input.dataset.workbookInput;
    const file = input.files[0];
    if (! file) return;
    const replacementAcknowledgement = matchingState.hasManualConfirmations
        ? await requestDestructiveApproval(`replace_workbook:${slot}`, `Replace the current ${slot === 'combined' ? 'combined' : slot.toUpperCase()} workbook.`)
        : null;
    if (matchingState.hasManualConfirmations && ! replacementAcknowledgement) { input.value = ''; return; }
    const feedback = document.querySelector(`[data-upload-feedback="${slot}"]`);
    feedback.textContent = 'Uploading and inspecting workbook…';
    input.disabled = true;
    const body = new FormData(); body.append('file', file); body.append('slot', slot); body.append('upload_mode', acceptanceState.mode);
    if (replacementAcknowledgement) {
        Object.entries(replacementAcknowledgement).forEach(([key, value]) => body.append(`acknowledgement[${key}]`, value || ''));
    }
    try {
        const result = await request('/acceptance-matcher/workbooks', { method: 'POST', body });
        if (replacementAcknowledgement) clearDerivedWorkspaceState();
        acceptanceState.workbooks[slot] = result.workbook; acceptanceState.suggestions = { ...acceptanceState.suggestions, ...result.suggestions };
        if (slot === 'combined') acceptanceState.sources = {}; else delete acceptanceState.sources[slot];
        feedback.innerHTML = `<strong>${escapeHtml(result.workbook.original_name)}</strong><span>${result.workbook.worksheets.length} worksheet(s) discovered</span>`;
        const required = acceptanceState.mode === 'workbook' ? ['aim', 'etl'] : [slot];
        await Promise.all(required.map(role => acceptanceState.suggestions[role] ? inspectRole(role, acceptanceState.suggestions[role]) : Promise.resolve()));
    } catch (error) { if (error.status === 409) await restoreAcceptanceWorkspace(); feedback.textContent = error.message; feedback.classList.add('is-error'); } finally { input.disabled = false; }
}

document.querySelectorAll('[data-workbook-input]').forEach(input => input.addEventListener('change', () => uploadWorkbook(input)));
uploadModeInputs.forEach(input => input.addEventListener('change', async () => {
    let resetAcknowledgement = null;
    if (Object.keys(acceptanceState.workbooks).length) {
        resetAcknowledgement = matchingState.hasManualConfirmations
            ? await requestDestructiveApproval('reset_workspace', `Switch to ${input.value === 'workbook' ? 'single-workbook' : 'separate-workbook'} mode and reset the Acceptance workspace.`)
            : (window.confirm('Switching modes removes current temporary uploads and mappings. Continue?') ? destructiveAcknowledgement('reset_workspace') : null);
        if (! resetAcknowledgement) { document.querySelector(`input[name="acceptanceUploadMode"][value="${acceptanceState.mode}"]`).checked = true; showUploadMode(acceptanceState.mode); return; }
    }
    if (Object.keys(acceptanceState.workbooks).length) {
        try {
            await request('/acceptance-matcher/workbooks', { method: 'DELETE', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ acknowledgement: resetAcknowledgement }) });
            clearDerivedWorkspaceState();
        } catch (error) {
            document.querySelector(`input[name="acceptanceUploadMode"][value="${acceptanceState.mode}"]`).checked = true;
            showUploadMode(acceptanceState.mode);
            await restoreAcceptanceWorkspace();
            showError(error);
            return;
        }
    }
    acceptanceState.mode = input.value; acceptanceState.workbooks = {}; acceptanceState.sources = {}; renderMappings();
}));

document.querySelector('#validateMappingBtn')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
        const payload = { upload_mode: acceptanceState.mode };
        for (const role of ['aim', 'etl']) { const source = acceptanceState.sources[role]; payload[role] = { workbook_id: source.workbook_id, worksheet_id: source.worksheet.id, header_row: source.header_row, columns: source.mappings }; }
        if (matchingState.hasManualConfirmations) {
            payload.acknowledgement = await requestDestructiveApproval('change_mapping', 'Apply the selected worksheet, header row, and column mapping.', await sha256(JSON.stringify(payload)));
            if (! payload.acknowledgement) { await restoreValidatedConfiguration(); return; }
        }
        const result = await request('/acceptance-matcher/mapping/validate', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) });
        if (matchingState.hasManualConfirmations) clearDerivedWorkspaceState();
        acceptanceState.validatedConfiguration = structuredClone(payload);
        delete acceptanceState.validatedConfiguration.acknowledgement;
        mappingStatus.hidden = false; mappingStatus.classList.remove('is-error'); mappingStatus.textContent = `${result.message} Mapping is ready for bounded extraction.`;
        document.querySelector('#extractDatasetBtn').hidden = false;
    } catch (error) { if (error.status === 409) await restoreAcceptanceWorkspace(); showError(error); } finally { button.disabled = false; }
});

async function loadDatasetPage(page = 1) {
    if (! datasetState.id) return;
    const datasetId = datasetState.id;
    const generation = datasetState.generation;
    const parameters = new URLSearchParams({ role: datasetState.role, page, search: document.querySelector('#datasetSearch').value, status: document.querySelector('#datasetStatus').value, duplicate: document.querySelector('#datasetDuplicate').value });
    const result = await request(`/acceptance-matcher/datasets/${datasetId}/records?${parameters}`);
    if (datasetState.id !== datasetId || datasetState.generation !== generation) return;
    datasetState.page = result.records.page;
    document.querySelector('#datasetBody').innerHTML = result.records.data.map(record => { const dateField = datasetState.role === 'aim' ? 'departure_date' : 'acceptance_date'; return `<tr><td>${record.source.row_number}</td><td><strong>${escapeHtml(record.normalized[dateField] || '—')}</strong><small>${escapeHtml(record.original[dateField] || '')}</small></td><td><strong>${escapeHtml(record.normalized.aircraft || '—')}</strong><small>${escapeHtml(record.original.aircraft || '')}</small></td><td><strong>${escapeHtml(record.normalized.flight_number || '—')}</strong><small>${escapeHtml(record.original.flight_number || '')}</small></td><td>${escapeHtml(record.validation.status)}${record.duplicate.is_duplicate ? ' · Duplicate' : ''}</td><td><button class="action-link" type="button" data-record-id="${record.record_id}">Inspect</button></td></tr>`; }).join('') || '<tr><td colspan="6">No records match the current filters.</td></tr>';
    const pagination = document.querySelector('#datasetPagination');
    pagination.innerHTML = `<span>${result.records.total} records · Page ${result.records.page} of ${result.records.last_page}</span><div><button class="btn btn-secondary" type="button" data-page="${Math.max(1, result.records.page - 1)}" ${result.records.page <= 1 ? 'disabled' : ''}>Previous</button><button class="btn btn-secondary" type="button" data-page="${Math.min(result.records.last_page, result.records.page + 1)}" ${result.records.page >= result.records.last_page ? 'disabled' : ''}>Next</button></div>`;
    pagination.querySelectorAll('[data-page]').forEach(button => button.addEventListener('click', () => loadDatasetPage(Number(button.dataset.page)).catch(showError)));
    document.querySelectorAll('[data-record-id]').forEach(button => button.addEventListener('click', () => inspectRecord(button.dataset.recordId).catch(showError)));
}

async function inspectRecord(identifier) {
    const result = await request(`/acceptance-matcher/datasets/${datasetState.id}/records/${identifier}`); const record = result.record; const inspector = document.querySelector('#recordInspector');
    inspector.hidden = false; inspector.innerHTML = `<div class="record-inspector-header"><h3>Source row ${record.source.row_number}</h3><button class="btn btn-secondary" type="button" data-close-inspector>Close</button></div><p>${escapeHtml(record.source.workbook_name)} · ${escapeHtml(record.source.worksheet_name)}</p><div class="record-value-grid"><section><h4>Original values</h4><pre>${escapeHtml(JSON.stringify(record.original, null, 2))}</pre></section><section><h4>Normalized values</h4><pre>${escapeHtml(JSON.stringify(record.normalized, null, 2))}</pre></section></div><h4>Data-quality issues</h4><ul>${record.validation.issues.map(issue => `<li><strong>${escapeHtml(issue.code)}</strong>: ${escapeHtml(issue.message)}</li>`).join('') || '<li>None</li>'}</ul>`;
    inspector.querySelector('[data-close-inspector]').addEventListener('click', () => { inspector.hidden = true; });
}

document.querySelector('#extractDatasetBtn')?.addEventListener('click', async event => {
    const button = event.currentTarget;
    event.currentTarget.disabled = true; mappingStatus.hidden = false; mappingStatus.textContent = 'Extracting bounded AIM and ETL datasets…';
    try {
        const body = {};
        if (matchingState.hasManualConfirmations) {
            const configuration = { upload_mode: acceptanceState.mode };
            for (const role of ['aim', 'etl']) { const source = acceptanceState.sources[role]; configuration[role] = { workbook_id: source.workbook_id, worksheet_id: source.worksheet.id, header_row: source.header_row, columns: source.mappings }; }
            body.acknowledgement = await requestDestructiveApproval('reextract_dataset', 'Extract a new dataset from the current validated source configuration.', await sha256(JSON.stringify(configuration)));
            if (! body.acknowledgement) return;
        }
        const result = await request('/acceptance-matcher/datasets', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }); if (body.acknowledgement) clearDerivedWorkspaceState(); datasetState.generation++; datasetState.id = result.dataset.id; datasetState.workspaceId = result.dataset.workspace_id; datasetState.sourceRevision = result.dataset.source_revision; document.querySelector('#matchingWorkspace').hidden = true; document.querySelector('#datasetWorkspace').hidden = false; document.querySelector('#datasetSummary').innerHTML = ['aim','etl'].map(role => { const summary=result.dataset.summaries[role]; return `<article><strong>${role.toUpperCase()}</strong><span>${summary.total} records · ${summary.valid} valid · ${summary.warning} warnings · ${summary.invalid} invalid · ${summary.blank_rows} blank rows</span></article>`; }).join(''); mappingStatus.textContent = `Extraction complete in ${result.dataset.duration_ms} ms.`; await loadDatasetPage(); document.querySelector('#datasetWorkspace').scrollIntoView({ behavior: 'smooth' });
    } catch(error) { if (error.status === 409) await restoreAcceptanceWorkspace(); showError(error); } finally { button.disabled = false; }
});
document.querySelectorAll('[data-dataset-role]').forEach(button => button.addEventListener('click', () => { datasetState.role=button.dataset.datasetRole;datasetState.page=1;document.querySelectorAll('[data-dataset-role]').forEach(item=>item.classList.toggle('is-active',item===button));loadDatasetPage().catch(showError); }));
let datasetSearchTimer;
document.querySelector('#datasetSearch')?.addEventListener('input', () => { clearTimeout(datasetSearchTimer); datasetSearchTimer=setTimeout(()=>loadDatasetPage(1).catch(showError),250); });
document.querySelector('#datasetStatus')?.addEventListener('change',()=>loadDatasetPage(1).catch(showError));
document.querySelector('#datasetDuplicate')?.addEventListener('change',()=>loadDatasetPage(1).catch(showError));

function renderMatchingSummary(summary) {
    if (acceptanceMatchCountTab) acceptanceMatchCountTab.textContent = summary.total_aim;
    document.querySelector('#matchingSummary').innerHTML = [
        ['Total AIM', summary.total_aim, 'total'], ['Total ETL', summary.total_etl, 'total'], ['Matched', summary.matched, 'matched'],
        ['Automatic', summary.automatically_matched ?? summary.matched, 'matched'], ['Manually Confirmed', summary.manually_confirmed ?? 0, 'matched'], ['Needs Review', summary.needs_review, 'needs-review'], ['Unmatched', summary.unmatched, 'unmatched'],
    ].map(([label, value, status]) => `<article class="matching-summary-card is-${status}"><span>${escapeHtml(label)}</span><strong>${value}</strong></article>`).join('');
    const exportAction = document.querySelector('#acceptanceExportAction');
    const exportButton = document.querySelector('#acceptanceExportBtn');
    if (exportAction) exportAction.hidden = false;
    if (exportButton) exportButton.disabled = ! datasetState.id || Number(summary.matched) < 1;
}

document.querySelector('#acceptanceExportBtn')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    if (! datasetState.id) return;
    button.disabled = true;
    button.textContent = 'Preparing Excel...';
    mappingStatus.hidden = false;
    mappingStatus.classList.remove('is-error');
    mappingStatus.textContent = 'Preparing the authoritative matched-record export...';
    try {
        const response = await fetch(`/acceptance-matcher/datasets/${encodeURIComponent(datasetState.id)}/export`, { headers: { Accept: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' } });
        if (! response.ok) {
            const result = await response.json().catch(() => ({}));
            throw new Error(result.error || 'The Acceptance Excel export could not be created.');
        }
        if (! (response.headers.get('content-type') || '').includes('spreadsheetml.sheet')) throw new Error('The server returned an invalid Excel export.');
        const blob = await response.blob();
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement('a');
        anchor.href = url;
        anchor.download = 'acceptance-matches.xlsx';
        anchor.click();
        URL.revokeObjectURL(url);
        mappingStatus.textContent = 'Acceptance Excel export downloaded.';
    } catch (error) {
        showError(error);
    } finally {
        button.textContent = 'Export Excel';
        button.disabled = false;
    }
});

async function loadMatchingPage(page = 1) {
    if (! datasetState.id) return;
    const datasetId = datasetState.id;
    const generation = datasetState.generation;
    const parameters = new URLSearchParams({ page, search: document.querySelector('#matchingSearch').value, classification: document.querySelector('#matchingClassification').value });
    const response = await request(`/acceptance-matcher/datasets/${datasetId}/matches?${parameters}`);
    if (datasetState.id !== datasetId || datasetState.generation !== generation) return;
    const results = response.results; matchingState.page = results.page; matchingState.runId = results.run.run_id; matchingState.hasManualConfirmations = results.run.has_manual_confirmations; matchingState.confirmationCount = results.run.manual_confirmation_count; matchingState.reviewStateRevision = results.run.review_state_revision; renderMatchingSummary(results.run.summary);
    document.querySelector('#matchingRunStatus').textContent = `${results.run.rule_version} · ${results.run.duration_ms} ms`;
    document.querySelector('#matchingBody').innerHTML = results.data.map(result => {
        const aim = result.aim; const etl = result.selected_etl; const classification = result.classification.replace('_', ' ');
        const etlText = etl ? `${escapeHtml(etl.normalized.flight_number || '—')}<small>${escapeHtml(etl.normalized.acceptance_date || '—')} · ${escapeHtml(etl.normalized.aircraft || '—')}<br>${escapeHtml(etl.original.user_sign || '—')} · ${escapeHtml(etl.original.flight_log_number || '—')}</small>` : '<span>—</span>';
        return `<tr><td><strong>${escapeHtml(aim.normalized.flight_number || '—')}</strong><small>Row ${aim.source.row_number}</small></td><td>${escapeHtml(aim.normalized.departure_date || '—')}<small>${escapeHtml(aim.normalized.aircraft || '—')}</small></td><td>${etlText}</td><td><span class="matching-status is-${result.classification.replace('_', '-')}">${escapeHtml(classification)}</span></td><td>${escapeHtml(result.explanation)}<small>${result.eligible_candidate_count} eligible candidate(s)</small></td><td><button class="action-link" type="button" data-match-result="${result.result_id}">View Details</button></td></tr>`;
    }).join('') || '<tr><td colspan="6">No matching results meet the current filters.</td></tr>';
    const pagination = document.querySelector('#matchingPagination');
    pagination.innerHTML = `<span>${results.total} AIM results · Page ${results.page} of ${results.last_page}</span><div><button class="btn btn-secondary" type="button" data-match-page="${Math.max(1, results.page - 1)}" ${results.page <= 1 ? 'disabled' : ''}>Previous</button><button class="btn btn-secondary" type="button" data-match-page="${Math.min(results.last_page, results.page + 1)}" ${results.page >= results.last_page ? 'disabled' : ''}>Next</button></div>`;
    pagination.querySelectorAll('[data-match-page]').forEach(button => button.addEventListener('click', () => loadMatchingPage(Number(button.dataset.matchPage)).catch(showError)));
    document.querySelectorAll('[data-match-result]').forEach(button => button.addEventListener('click', () => inspectMatchingResult(button.dataset.matchResult).catch(showError)));
}

async function inspectMatchingResult(identifier, candidatePage = 1, preserveSelection = false) {
    const inspectionGeneration = ++matchingState.inspectionGeneration;
    const datasetId = datasetState.id;
    const datasetGeneration = datasetState.generation;
    if (! preserveSelection || matchingState.reviewResultId !== identifier) {
        matchingState.reviewResultId = identifier;
        matchingState.selectedCandidate = null;
        matchingState.reviewerNote = '';
    }
    const [detail, candidateResponse] = await Promise.all([
        request(`/acceptance-matcher/datasets/${datasetId}/matches/${identifier}`),
        request(`/acceptance-matcher/datasets/${datasetId}/matches/${identifier}/candidates?page=${candidatePage}`),
    ]);
    if (inspectionGeneration !== matchingState.inspectionGeneration || datasetId !== datasetState.id || datasetGeneration !== datasetState.generation) return;
    const refreshedSelection = candidateResponse.candidates.data.find(candidate => candidate.etl_record_id === matchingState.selectedCandidate?.etl_record_id);
    if (refreshedSelection) matchingState.selectedCandidate = refreshedSelection;
    const result = detail.result; const inspector = document.querySelector('#matchingInspector');
    const candidates = candidateResponse.candidates.data.map(candidate => `<li><strong>${escapeHtml(candidate.normalized.flight_number || '—')}</strong> · ${escapeHtml(candidate.normalized.acceptance_date || '—')} · ${escapeHtml(candidate.normalized.aircraft || '—')} · Date ${candidate.date_difference === null ? 'informational / unavailable' : `${candidate.date_difference.signed_days} day(s) apart`} · <span>${candidate.available ? 'Available' : escapeHtml(candidate.blocking_reason)}</span></li>`).join('') || '<li>No eligible ETL candidates.</li>';
    inspector.hidden = false; inspector.innerHTML = `<div class="record-inspector-header"><h3>${escapeHtml(result.classification.replace('_', ' '))}: ${escapeHtml(result.aim.normalized.flight_number || '—')}</h3><button class="btn btn-secondary" type="button" data-close-match-inspector>Close</button></div><p>${escapeHtml(result.explanation)}</p><div class="record-value-grid"><section><h4>AIM source</h4><pre>${escapeHtml(JSON.stringify(result.aim, null, 2))}</pre></section><section><h4>Automatic ETL assignment</h4><pre>${escapeHtml(JSON.stringify(result.selected_etl, null, 2))}</pre></section></div><h4>Classification reasons</h4><ul>${result.reasons.map(reason => `<li>${escapeHtml(reason)}</li>`).join('')}</ul><h4>Eligible ETL candidates (${candidateResponse.candidates.total})</h4><ul>${candidates}</ul>`;
    if (result.confirmation) {
        const provenance = document.createElement('section');
        provenance.className = 'confirmation-provenance';
        provenance.innerHTML = `<h4>Manual confirmation provenance</h4><p><strong>${escapeHtml(result.confirmation.reviewer_display_name || 'Former or unavailable user')}</strong> · ${escapeHtml(result.confirmation.confirmed_at)} · Manual match</p><p>${escapeHtml(result.confirmation.note || 'No reviewer note.')}</p>`;
        inspector.append(provenance);
    }
    if (result.classification === 'needs_review') {
        const review = document.createElement('section');
        review.className = 'manual-review-panel';
        review.innerHTML = `<h4>Select one candidate</h4><div class="review-candidate-list">${candidateResponse.candidates.data.map(candidate => `<label class="review-candidate"><input type="radio" name="reviewCandidate" value="${escapeHtml(candidate.etl_record_id)}" ${candidate.available ? '' : 'disabled'}><span><strong>${escapeHtml(candidate.normalized.flight_number)}</strong> · ${escapeHtml(candidate.normalized.acceptance_date || '—')} · ${escapeHtml(candidate.normalized.aircraft || '—')}<small>Date: ${candidate.date_difference === null ? 'informational / unavailable' : `${candidate.date_difference.signed_days} day(s) apart`} · Aircraft: exact · User Sign: ${escapeHtml(candidate.original.user_sign || '—')} · FlightLogNo: ${escapeHtml(candidate.original.flight_log_number || '—')} · ${candidate.available ? 'Available' : escapeHtml(candidate.blocking_reason)}</small></span></label>`).join('')}</div><label class="review-note">Reviewer note (optional)<textarea maxlength="500"></textarea></label><button class="btn btn-primary" type="button" disabled>Confirm Match</button>`;
        inspector.append(review);
        review.insertAdjacentHTML('afterbegin', `<div class="selected-candidate-summary">${matchingState.selectedCandidate ? `${matchingState.selectedCandidate.available ? 'Selected' : 'Selection unavailable'}: ${escapeHtml(matchingState.selectedCandidate.normalized.flight_number)} · ETL row ${matchingState.selectedCandidate.source.row_number}${matchingState.selectedCandidate.available ? '' : ` · ${escapeHtml(matchingState.selectedCandidate.blocking_reason)}`} <button class="action-link" data-clear-candidate type="button">Clear</button>` : 'No candidate selected.'}</div>`);
        review.querySelector(`input[value="${CSS.escape(matchingState.selectedCandidate?.etl_record_id || '')}"]`)?.setAttribute('checked', 'checked');
        review.querySelector('textarea').value = matchingState.reviewerNote;
        review.querySelector('textarea').addEventListener('input', event => { matchingState.reviewerNote = event.currentTarget.value; });
        review.insertAdjacentHTML('beforeend', `<div class="dataset-pagination"><span>Candidate page ${candidateResponse.candidates.page} of ${candidateResponse.candidates.last_page}</span><div><button class="btn btn-secondary" data-candidate-page="${Math.max(1, candidatePage - 1)}" type="button" ${candidatePage <= 1 ? 'disabled' : ''}>Previous</button><button class="btn btn-secondary" data-candidate-page="${Math.min(candidateResponse.candidates.last_page, candidatePage + 1)}" type="button" ${candidatePage >= candidateResponse.candidates.last_page ? 'disabled' : ''}>Next</button></div></div>`);
        const confirmButton = review.querySelector('.review-note + .btn-primary');
        confirmButton.disabled = matchingState.selectedCandidate === null || ! matchingState.selectedCandidate.available;
        review.querySelectorAll('input').forEach(input => input.addEventListener('change', () => { matchingState.selectedCandidate = candidateResponse.candidates.data.find(candidate => candidate.etl_record_id === input.value); inspectMatchingResult(identifier, candidatePage, true).catch(showError); }));
        review.querySelector('[data-clear-candidate]')?.addEventListener('click', () => { matchingState.selectedCandidate = null; inspectMatchingResult(identifier, candidatePage, true).catch(showError); });
        review.querySelectorAll('[data-candidate-page]').forEach(button => button.addEventListener('click', () => inspectMatchingResult(identifier, Number(button.dataset.candidatePage), true).catch(showError)));
        confirmButton.addEventListener('click', async () => {
            const candidate = matchingState.selectedCandidate;
            if (! candidate) return;
            const dialog = document.querySelector('#acceptanceConfirmDialog');
            const dialogSubmit = document.querySelector('#acceptanceConfirmSubmit');
            const dialogError = document.querySelector('#acceptanceConfirmError');
            document.querySelector('#acceptanceConfirmComparison').innerHTML = `<div class="record-value-grid"><section><h3>AIM Record</h3><dl><dt>Dep. Date (informational)</dt><dd>${escapeHtml(result.aim.original.departure_date || '—')}</dd><dt>A/C (primary)</dt><dd>${escapeHtml(result.aim.original.aircraft || '—')}</dd><dt>Flight (primary)</dt><dd>${escapeHtml(result.aim.original.flight_number || '—')}</dd><dt>Source row</dt><dd>${result.aim.source.row_number}</dd></dl></section><section><h3>Selected ETL Record</h3><dl><dt>Acceptance Date (informational)</dt><dd>${escapeHtml(candidate.original.acceptance_date || '—')}</dd><dt>Aircraft (primary)</dt><dd>${escapeHtml(candidate.original.aircraft || '—')}</dd><dt>Flight Number (primary)</dt><dd>${escapeHtml(candidate.original.flight_number || '—')}</dd><dt>Source row</dt><dd>${candidate.source.row_number}</dd><dt>User Sign</dt><dd>${escapeHtml(candidate.original.user_sign || '—')}</dd><dt>FlightLogNo</dt><dd>${escapeHtml(candidate.original.flight_log_number || '—')}</dd></dl></section></div><p>Date: informational only${candidate.date_difference === null ? '' : ` (${candidate.date_difference.signed_days} day(s) apart)`} · Aircraft: exact · ${candidate.available ? 'Available' : escapeHtml(candidate.blocking_reason)}</p>`;
            dialogError.hidden = true;
            openAccessibleDialog(dialog);
            dialogSubmit.onclick = async () => {
                dialogSubmit.disabled = true;
                try {
                    const response = await request(`/acceptance-matcher/datasets/${datasetState.id}/matches/${result.result_id}/confirm`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ run_id: result.run_id, etl_record_id: candidate.etl_record_id, expected_revision: result.revision, note: matchingState.reviewerNote || null }) });
                    dialog.close(); mappingStatus.hidden = false; mappingStatus.classList.remove('is-error'); mappingStatus.textContent = response.message; inspector.hidden = true; matchingState.inspectionGeneration++; await loadMatchingPage(matchingState.page);
                } catch (error) {
                    dialogError.textContent = error.message;
                    dialogError.dataset.conflictReason = error.result?.reason || 'confirmation_error';
                    dialogError.hidden = false;
                    await loadMatchingPage(matchingState.page).catch(() => {});
                    await inspectMatchingResult(identifier, candidatePage, true).catch(() => {});
                } finally { dialogSubmit.disabled = false; }
            };
        });
    }
    inspector.querySelector('[data-close-match-inspector]').addEventListener('click', () => { inspector.hidden = true; });
}

async function runMatching(event) {
    const button = event.currentTarget;
    if (! datasetState.id) return;
    const rerunAcknowledgement = matchingState.hasManualConfirmations ? await requestDestructiveApproval('rerun_matching', 'Rerun deterministic matching for the current dataset.') : null;
    const reset = rerunAcknowledgement !== null;
    if (matchingState.hasManualConfirmations && ! rerunAcknowledgement) return;
    button.disabled = true; button.textContent = 'Running Matching…'; mappingStatus.hidden = false; mappingStatus.textContent = 'Running deterministic matching without fuzzy scores…';
    try { const response = await request(`/acceptance-matcher/datasets/${datasetState.id}/match`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ reset_confirmations: reset, expected_run_id: reset ? matchingState.runId : null, expected_confirmation_count: reset ? matchingState.confirmationCount : null, acknowledgement: rerunAcknowledgement }) }); matchingState.reviewResultId = null; matchingState.selectedCandidate = null; matchingState.reviewerNote = ''; matchingState.inspectionGeneration++; renderMatchingSummary(response.matching.summary); document.querySelector('#matchingRunStatus').textContent = `${response.matching.rule_version} · ${response.matching.duration_ms} ms`; document.querySelector('#matchingWorkspace').hidden = false; document.querySelector('#matchingInspector').hidden = true; mappingStatus.textContent = `Matching complete: ${response.matching.summary.matched} matched, ${response.matching.summary.needs_review} need review, ${response.matching.summary.unmatched} unmatched.`; await loadMatchingPage(1); document.querySelector('#matchingWorkspace').scrollIntoView({ behavior: 'smooth' }); } catch (error) { await restoreAcceptanceWorkspace(); showError(error); } finally { button.disabled = false; button.textContent = button.id === 'rerunMatchingBtn' ? 'Restart Matching' : 'Run Matching'; }
}
document.querySelectorAll('#runMatchingBtn, #rerunMatchingBtn').forEach(button => button.addEventListener('click', runMatching));
let matchingSearchTimer;
document.querySelector('#matchingSearch')?.addEventListener('input', () => { clearTimeout(matchingSearchTimer); matchingSearchTimer=setTimeout(()=>loadMatchingPage(1).catch(showError),250); });
document.querySelector('#matchingClassification')?.addEventListener('change',()=>loadMatchingPage(1).catch(showError));

let bootstrapGeneration = 0;

async function restoreAcceptanceWorkspace() {
    const requestGeneration = ++bootstrapGeneration;
    const status = document.querySelector('#workspaceBootstrapStatus');
    status.hidden = false;
    status.classList.remove('is-error');
    status.textContent = 'Loading saved Acceptance workspaceâ€¦';
    try {
        const response = await request('/acceptance-matcher/workspace');
        if (requestGeneration !== bootstrapGeneration) return;
        const workspace = response.workspace;
        acceptanceState.mode = workspace.upload_mode;
        acceptanceState.workbooks = workspace.workbooks || {};
        acceptanceState.sources = {};
        document.querySelector(`input[name="acceptanceUploadMode"][value="${CSS.escape(workspace.upload_mode)}"]`).checked = true;
        showUploadMode(workspace.upload_mode);
        Object.entries(acceptanceState.workbooks).forEach(([slot, workbook]) => {
            const feedback = document.querySelector(`[data-upload-feedback="${slot}"]`);
            if (feedback) feedback.innerHTML = `<strong>${escapeHtml(workbook.original_name)}</strong><span>${workbook.worksheets.length} worksheet(s) restored from the server</span>`;
        });
        if (workspace.configuration) {
            acceptanceState.validatedConfiguration = structuredClone(workspace.configuration);
            for (const role of ['aim', 'etl']) {
                const configured = workspace.configuration[role];
                await inspectRole(role, configured.worksheet_id, configured.header_row);
                if (requestGeneration !== bootstrapGeneration) return;
                acceptanceState.sources[role].mappings = { ...configured.columns };
            }
            renderMappings();
            document.querySelector('#extractDatasetBtn').hidden = false;
            mappingStatus.hidden = false;
            mappingStatus.classList.remove('is-error');
            mappingStatus.textContent = 'Validated upload and mapping restored from the server.';
        }
        datasetState.generation++;
        datasetState.workspaceId = workspace.workspace_id;
        datasetState.id = workspace.dataset?.id || null;
        datasetState.sourceRevision = workspace.dataset?.source_revision || null;
        matchingState.reviewResultId = null;
        matchingState.selectedCandidate = null;
        matchingState.reviewerNote = '';
        document.querySelector('#recordInspector').hidden = true;
        document.querySelector('#matchingInspector').hidden = true;
        const confirmationDialog = document.querySelector('#acceptanceConfirmDialog');
        if (confirmationDialog.open) confirmationDialog.close();
        document.querySelector('#datasetWorkspace').hidden = ! workspace.dataset;
        document.querySelector('#matchingWorkspace').hidden = ! workspace.matching;
        if (workspace.dataset) {
            document.querySelector('#datasetSummary').innerHTML = ['aim', 'etl'].map(role => { const summary = workspace.dataset.summaries[role]; return `<article><strong>${role.toUpperCase()}</strong><span>${summary.total} records Â· ${summary.valid} valid Â· ${summary.warning} warnings Â· ${summary.invalid} invalid Â· ${summary.blank_rows} blank rows</span></article>`; }).join('');
            await loadDatasetPage(1);
        }
        if (workspace.matching) {
            matchingState.runId = workspace.matching.run_id;
            matchingState.hasManualConfirmations = workspace.matching.has_manual_confirmations;
            matchingState.confirmationCount = workspace.matching.manual_confirmation_count;
            matchingState.reviewStateRevision = workspace.matching.review_state_revision;
            renderMatchingSummary(workspace.matching.summary);
            document.querySelector('#matchingRunStatus').textContent = `${workspace.matching.rule_version} Â· ${workspace.matching.duration_ms} ms`;
            if (workspace.matching.requires_rerun) {
                document.querySelector('#matchingBody').innerHTML = '<tr><td colspan="6">This matching run uses an earlier policy. Restart matching before viewing, confirming, or exporting results.</td></tr>';
                document.querySelector('#matchingPagination').innerHTML = '';
                document.querySelector('#acceptanceExportBtn').disabled = true;
                mappingStatus.hidden = false;
                mappingStatus.classList.add('is-error');
                mappingStatus.textContent = 'This matching run uses an earlier policy. Restart matching to apply Flight Number and Aircraft policy V2.';
            } else {
                await loadMatchingPage(1);
            }
        }
        status.textContent = workspace.recovery?.message || (workspace.stage === 'empty' ? 'No saved Acceptance workspace. Upload source workbooks to begin.' : 'Saved Acceptance workspace restored.');
        status.classList.toggle('is-error', Boolean(workspace.recovery));
        setWorkspaceControlsDisabled(false);
    } catch (error) {
        if (requestGeneration !== bootstrapGeneration) return;
        status.classList.add('is-error');
        status.innerHTML = `${escapeHtml(error.message)} <button class="action-link" id="retryWorkspaceBootstrap" type="button">Retry</button>`;
        document.querySelector('#retryWorkspaceBootstrap').addEventListener('click', restoreAcceptanceWorkspace, { once: true });
    }
}

restoreAcceptanceWorkspace();
