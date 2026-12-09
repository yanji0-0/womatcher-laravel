<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="description" content="PDF-based work order matching workspace">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>Work Order Matcher</title>
  <link rel="icon" type="image/png" href="{{ asset('images/aviation-maintenance-logo.png') }}">
  <link rel="apple-touch-icon" href="{{ asset('images/aviation-maintenance-logo.png') }}">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <script>document.documentElement.dataset.theme=localStorage.getItem('wom-theme')||((window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light')</script>
  @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body data-extract-url="{{ route('extractions.store') }}" data-match-url="{{ route('matches.store') }}" data-export-xlsx-url="{{ route('matches.export.xlsx') }}">
  <header class="topbar">
    <a class="brand" href="#" aria-label="Work Order Matcher home">
      <img class="brand-logo" src="{{ asset('images/aviation-maintenance-logo.png') }}" alt="" aria-hidden="true">
      <span>Work Order Matcher</span>
    </a>
    <div class="topbar-actions">
      <div class="account-controls">
        <details class="account-menu">
          <summary
            class="account-identity"
            aria-label="Account options for {{ auth()->user()->name }}"
            title="{{ auth()->user()->name }}"
          >
            <span class="account-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 1)) }}</span>
            <span class="account-copy">
              <span class="account-name">{{ auth()->user()->name }}</span>
              <span class="account-role">{{ ucfirst(auth()->user()->role) }}</span>
            </span>
            <svg class="account-caret" viewBox="0 0 16 16" aria-hidden="true"><path d="m3 6 5 5 5-5"/></svg>
          </summary>
          <div class="account-dropdown">
            <div class="account-dropdown-info">
              <strong>{{ auth()->user()->name }}</strong>
              <span>{{ auth()->user()->email }}</span>
              <span class="account-role">{{ ucfirst(auth()->user()->role) }}</span>
            </div>
            @if (auth()->user()->role === \App\Models\User::ROLE_ADMIN)
              <a class="account-dropdown-link" href="{{ route('admin.dashboard') }}">Admin dashboard</a>
            @endif
            <form method="POST" action="{{ route('logout') }}">
              @csrf
              <button class="account-logout" type="submit">Log out</button>
            </form>
          </div>
        </details>
      </div>
      <button class="theme-toggle" id="themeToggle" type="button" aria-label="Switch to dark mode" aria-pressed="false" title="Switch appearance">
        <svg class="theme-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3.5"/><path d="M12 2v2M12 20v2M4.93 4.93l1.42 1.42M17.65 17.65l1.42 1.42M2 12h2M20 12h2M4.93 19.07l1.42-1.42M17.65 6.35l1.42-1.42"/></svg>
        <svg class="theme-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 15.2A8.5 8.5 0 0 1 8.8 4 8.5 8.5 0 1 0 20 15.2Z"/></svg>
        <span id="themeLabel">Dark</span>
      </button>
      <button class="btn btn-secondary btn-compact" id="newSessionBtn">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
        New Session
      </button>
    </div>
  </header>

  <main class="app-shell">
    <nav class="workspace-tabs" aria-label="Workspace sections">
      <button class="tab is-active" data-view="workspace"><svg viewBox="0 0 24 24"><path d="M3 3h18v18H3zM3 9h18M9 21V9"/></svg>Workspace</button>
      <button class="tab" data-view="records"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></svg>Extracted Records <span class="tab-count" id="recordCountTab">0</span></button>
      <button class="tab" data-view="matches"><svg viewBox="0 0 24 24"><path d="M8 7h11M8 12h11M8 17h11M3 7h1M3 12h1M3 17h1"/></svg>Matching Results <span class="tab-count" id="matchCountTab">0</span></button>
    </nav>

    <section id="workspaceView" class="view is-active">
      <div class="section-heading">
        <div><p class="eyebrow">File Intake</p><h1>Upload source documents</h1></div>
        <div class="heading-actions">
          <button class="btn btn-ghost" id="resetBtn" disabled>Reset Matching</button>
          <button class="btn btn-primary" id="rerunBtn" disabled><svg viewBox="0 0 24 24"><path d="M20 11a8 8 0 1 1-2.34-5.66L20 7M20 3v4h-4"/></svg>Run Matching</button>
        </div>
      </div>

      <div class="demo-notice"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="M12 11v5M12 8h.01"/></svg><span><strong>Single source file:</strong> Upload one text-based PDF or XLSX containing the complete W/O table. The original upload is previewed below after selection.</span></div>

      <div class="upload-grid">
        <article class="upload-card single-upload-card" data-type="source">
          <div class="upload-card-header"><div class="file-type-icon"><svg viewBox="0 0 24 24"><path d="M7 3h7l4 4v14H7zM14 3v5h5M10 13h5M10 17h5"/></svg></div><div><h2>Work order source file</h2><p>PDF or XLSX containing 7-digit Sequence and 9-digit ELB WO values in the W/O column</p></div></div>
          <div class="drop-zone" id="sourceDrop"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4M7 9l5-5 5 5M5 20h14"/></svg><strong>Drop PDF or XLSX here</strong><span>or</span><button class="btn btn-secondary browse-btn" data-target="sourceInput">Browse Files</button><input type="file" accept="application/pdf,.pdf,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,.xlsx" id="sourceInput" hidden></div>
          <div class="file-area" id="sourceFiles"></div>
        </article>
      </div>

      <section class="source-preview" id="sourcePreview" hidden>
        <div class="source-preview-header">
          <div><p class="eyebrow">Original Upload</p><h2 id="sourcePreviewTitle">Source file preview</h2><p id="sourcePreviewMeta"></p></div>
          <button class="btn btn-secondary" id="togglePreviewBtn" type="button" aria-expanded="true">Hide Preview</button>
        </div>
        <div class="source-preview-body" id="sourcePreviewBody"></div>
      </section>

      <section class="workspace-overview">
        <div class="section-heading compact"><div><p class="eyebrow">Processing Overview</p><h2>Current session</h2></div></div>
        <div class="metric-grid">
          <article class="metric"><span class="metric-label">Source file</span><strong id="pdfMetric">0</strong><small>one file per session</small></article>
          <article class="metric"><span class="metric-label">Extracted records</span><strong id="recordMetric">0</strong><small id="recordMetricDetail">Waiting for PDF upload</small></article>
          <article class="metric"><span class="metric-label">Potential matches</span><strong id="potentialMetric">0</strong><small>ready for review</small></article>
          <article class="metric"><span class="metric-label">Confirmed</span><strong id="confirmedMetric">0</strong><small>approved matches</small></article>
        </div>
      </section>
    </section>

    <section id="recordsView" class="view">
      <div class="section-heading"><div><p class="eyebrow">Source Data</p><h1>Extracted records</h1></div><span class="record-count" id="recordCountLabel">0 records</span></div>
      <div class="table-toolbar">
        <label class="search-field"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg><input id="recordSearch" type="search" placeholder="Search identifiers or descriptions"></label>
        <select id="recordTypeFilter" class="select-control" aria-label="Filter by record type"><option value="all">All record types</option><option value="Sequence">Sequence</option><option value="ELB WO">ELB WO</option></select>
        <select id="recordSort" class="select-control" aria-label="Sort records"><option value="newest">Date: newest first</option><option value="oldest">Date: oldest first</option></select>
      </div>
      <div class="table-container"><table><thead><tr><th>Record Type</th><th>Sequence No. / ELB WO</th><th><button class="sort-button" data-sort-records>Date <svg viewBox="0 0 24 24"><path d="m7 10 5 5 5-5"/></svg></button></th><th>Work Description</th><th>Source PDF</th><th>Extraction Status</th></tr></thead><tbody id="recordsBody"></tbody></table></div>
      <div class="empty-state" id="recordsEmpty"><div class="empty-icon"><svg viewBox="0 0 24 24"><path d="M7 3h7l4 4v14H7zM14 3v5h5"/><path d="M10 13h5M10 17h5"/></svg></div><h3>No extracted records</h3><p>Upload one source PDF or XLSX to begin extraction.</p><button class="btn btn-secondary" data-go="workspace">Go to Upload</button></div>
      <div class="pagination" id="recordPagination"></div>
    </section>

    <section id="matchesView" class="view">
      <div class="section-heading"><div><p class="eyebrow">Match Review</p><h1>Matching results</h1></div><button class="btn btn-primary" id="exportBtn"><svg viewBox="0 0 24 24"><path d="M12 3v12M7 10l5 5 5-5M5 21h14"/></svg>Export Excel</button></div>
      <div class="result-tabs" role="tablist" aria-label="Matching result sections">
        <button class="result-tab is-active" role="tab" aria-selected="true" data-result-tab="matched">Matched <span id="matchedCount">0</span></button>
        <button class="result-tab" role="tab" aria-selected="false" data-result-tab="review">Needs Review <span id="reviewCount">0</span></button>
      </div>
      <section class="result-panel is-active" id="matchedPanel" data-result-panel="matched">
        <div class="result-heading"><div><h2>Matched</h2><p>Automatically matched and manually confirmed Sequence-to-ELB pairs.</p></div><strong id="matchedTotal">0 pairs</strong></div>
        <div class="table-toolbar matches-toolbar">
          <label class="search-field"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg><input id="matchedSearch" type="search" placeholder="Search Sequence or ELB WO"></label>
          <select id="matchedSort" class="select-control" aria-label="Sort matched results">
            <option value="sequence-asc">Sequence No.: ascending</option>
            <option value="sequence-desc">Sequence No.: descending</option>
            <option value="score-asc">Match Score: ascending</option>
            <option value="score-desc">Match Score: descending</option>
          </select>
        </div>
        <div class="table-container"><table class="match-table"><thead><tr><th>7-digit Sequence No.</th><th>9-digit ELB WO</th><th>Final Match Score</th><th>Action</th></tr></thead><tbody id="matchedBody"></tbody></table></div>
        <div class="empty-state" id="matchedEmpty"><div class="empty-icon"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/></svg></div><h3>No matched pairs</h3><p>Eligible pairs scoring at least 80% will appear here.</p></div>
      </section>
      <section class="result-panel" id="reviewPanel" data-result-panel="review">
        <div class="result-heading"><div><h2>Needs Review</h2><p>Pairs below the threshold, missing a valid score or ELB candidate, or blocked by unresolved matching conflicts.</p></div><strong id="reviewTotal">0 records</strong></div>
        <div class="table-toolbar matches-toolbar">
          <label class="search-field"><svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg><input id="reviewSearch" type="search" placeholder="Search Sequence or ELB WO"></label>
          <select id="reviewStatusFilter" class="select-control" aria-label="Filter review records by status">
            <option value="all">All review records</option>
            <option value="review">Needs Review</option>
            <option value="rejected">Rejected</option>
          </select>
          <select id="reviewScoreSort" class="select-control" aria-label="Sort review records">
            <option value="score-asc">Match Score: ascending</option>
            <option value="score-desc">Match Score: descending</option>
            <option value="sequence-asc">Sequence No.: ascending</option>
            <option value="sequence-desc">Sequence No.: descending</option>
          </select>
        </div>
        <div class="table-container"><table class="match-table review-table"><thead><tr><th>7-digit Sequence No.</th><th>Suggested 9-digit ELB WO</th><th>Match Score</th><th>Action</th></tr></thead><tbody id="reviewBody"></tbody></table></div>
        <div class="empty-state" id="reviewEmpty"><div class="empty-icon"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5 5.5-5.5"/></svg></div><h3>No records need review</h3><p>Uncertain and unmatched records will appear here after matching.</p></div>
      </section>
    </section>
  </main>

  <footer class="site-footer">
    <div class="site-footer-inner">
      <div class="footer-brand">
        <img class="brand-logo footer-logo" src="{{ asset('images/aviation-maintenance-logo.png') }}" alt="" aria-hidden="true">
        <div><strong>Work Order Matcher</strong><span>Layout-aware extraction and assisted record matching</span></div>
      </div>
      <div class="footer-details">
        <a href="https://github.com/yanji0-0/womatcher-laravel" target="_blank" rel="noopener noreferrer" aria-label="Open Work Order Matcher on GitHub">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 22v-4a4.8 4.8 0 0 0-1-3.5c3.3-.4 6.8-1.6 6.8-7A5.4 5.4 0 0 0 19.4 4 5 5 0 0 0 19.3.5S18.2.1 15 1.8a13.4 13.4 0 0 0-7 0C4.8.1 3.7.5 3.7.5A5 5 0 0 0 3.6 4a5.4 5.4 0 0 0-1.4 3.7c0 5.3 3.5 6.5 6.8 7A4.8 4.8 0 0 0 8 18v4M8 19c-3 .9-3-1.5-4-2"/></svg>
          GitHub
        </a>
        <span class="footer-status"><i></i>Hosted on Render</span>
        <span>Version 1.0 · November 2026</span>
      </div>
    </div>
    <p class="footer-note">Matching results are decision-support suggestions. Verify records against the source document before confirmation.</p>
  </footer>

  <aside class="drawer" id="reviewDrawer" aria-hidden="true" aria-label="Match review panel">
    <div class="drawer-backdrop" data-close-drawer></div>
    <div class="drawer-panel" role="dialog" aria-modal="true">
      <header class="drawer-header"><div><p class="eyebrow">Match Review</p><h2>Compare records</h2></div><button class="icon-btn" data-close-drawer aria-label="Close review"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
      <div class="drawer-body" id="drawerBody"></div>
    </div>
  </aside>

  <div class="modal" id="confirmModal" aria-hidden="true"><div class="modal-backdrop" data-close-modal></div><div class="modal-panel" role="dialog" aria-modal="true" aria-labelledby="modalTitle"><div class="modal-icon"><svg viewBox="0 0 24 24"><path d="M12 9v4M12 17h.01"/><circle cx="12" cy="12" r="9"/></svg></div><h2 id="modalTitle">Confirm action</h2><p id="modalMessage"></p><div class="modal-actions"><button class="btn btn-secondary" data-close-modal>Cancel</button><button class="btn btn-danger" id="modalConfirmBtn">Confirm</button></div></div></div>

  <div class="modal" id="exportModal" aria-hidden="true"><div class="modal-backdrop" data-close-export></div><div class="modal-panel export-modal" role="dialog" aria-modal="true" aria-labelledby="exportTitle"><header class="modal-header"><div><p class="eyebrow">Matched Work Orders</p><h2 id="exportTitle">Export matched pairs</h2></div><button class="icon-btn" data-close-export aria-label="Close export"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header><div class="export-summary"><div><span>Matched pairs</span><strong id="exportCount">0</strong></div><div><label for="exportFilename">Export filename</label><input class="export-filename-input" id="exportFilename" type="text" value="matched-work-order-pairs" maxlength="120" spellcheck="false" aria-describedby="exportFilenameHint"></div><div><span>Available formats</span><strong>CSV and Excel workbook</strong></div></div><p class="export-note" id="exportFilenameHint">CSV columns: 7-digit Sequence No., 9-digit ELB WO, AC_REG, DEFECT_ID, CLOSING_DATE, CLOSING_STATION, STATE. Excel adds ESIGN DOC as column 8. The appropriate .csv or .xlsx extension is added automatically.</p><div class="modal-actions"><button class="btn btn-secondary" data-close-export>Cancel</button><button class="btn btn-secondary" id="downloadCsvBtn"><svg viewBox="0 0 24 24"><path d="M12 3v12M7 10l5-5 5 5M5 21h14"/></svg>Export CSV</button><button class="btn btn-primary" id="downloadXlsxBtn"><svg viewBox="0 0 24 24"><path d="M12 3v12M7 10l5-5 5 5M5 21h14"/></svg>Export Excel</button></div></div></div>

  <div class="toast-region" id="toastRegion" aria-live="polite"></div>
  <div class="loading-overlay" id="loadingOverlay" aria-hidden="true"><div class="loading-content"><span class="spinner"></span><strong>Matching work orders...</strong><span>Comparing dates, references, and descriptions.</span></div></div>

</body>
</html>
