# Acceptance Matcher Technical Specification

## Phase 01 scope

Phase 01 adds the Acceptance Matcher as a second authenticated workspace beside the Work Order Matcher. It provides feature navigation, an overview page, the Acceptance workspace, and a working choice between two source layouts. It does not upload, extract, match, confirm, or export records.

The current architecture keeps the mature Work Order Matcher isolated in its existing Blade and JavaScript entry point. The overview and Acceptance pages share a lightweight application layout and a separate frontend entry point. This prevents unfinished Acceptance behavior from affecting Work Order processing.

## Source layouts

The future intake flow must accept either:

1. Two separate Excel workbooks: one AIM source and one ETL source.
2. One Excel workbook containing worksheets named exactly `AIM_Flight Number` and `ETL_Flight Number`.

Sheet names and required columns must be validated before extraction. A validation failure must identify the missing workbook, sheet, or column and must not continue to matching.

## Authoritative matching policy V2

Matching policy V2 uses the normalized Flight Number and Aircraft combination as the only candidate key. Both identifiers must be present and equal. Date values are informational only: they remain available for preview, comparison, audit evidence, and the exported AIM departure-date column, but they do not affect discovery, eligibility, automatic assignment, ranking, ordering, manual confirmation, conflict resolution, classification, or export.

A unique available ETL physical record with the same composite key is automatically `matched` unless its nonblank FlightLogNo conflicts with another assignment. Multiple ETL records with the same key, multiple AIM records competing for one ETL record, source duplicates, or assignment conflicts are `needs_review`; no first candidate or date-nearest candidate is selected automatically. A record is `unmatched` when no valid ETL record has both identifiers or either AIM primary identifier is missing. Manual confirmation accepts only available candidates with both exact identifiers.

Candidate discovery uses the indexed `(role, normalized_flight, normalized_aircraft)` key and retains the configured per-AIM expansion limit without truncation. Candidate presentation uses physical ETL row and record ID for deterministic ordering; date never breaks ties. The rule version is `acceptance-matching-v2`.

Missing, ambiguous, invalid, formula-error, or unmapped dates are retained as data-quality warnings and do not invalidate an otherwise matchable row. Date mappings are optional. Aircraft and Flight Number remain required. Header aliases support both `etl_flightno` and `etl_flightnumber` forms.

Existing V1 runs are reported as policy-incompatible and require a controlled rerun before results, confirmation, or export. If confirmations exist, the existing exact-state destructive acknowledgement is required. Confirmations and audit events are not silently deleted or rewritten.

The V2 regression matrix covers identical, one-day, two-day, seven-day, large, blank, and invalid date combinations; primary-field mismatch and absence; normalized equality; duplicate candidates; AIM competition; FlightLogNo conflicts; date-independent manual confirmation; audit and export integrity; separate/combined upload; restoration; destructive rerun protection; performance; and Work Order Matcher isolation.

Final local V2 verification under `memory_limit=256M` passed 285 Laravel tests with 4,132 assertions, 8 frontend tests, and 30 Playwright tests. The full Laravel run measured 2,000 AIM + 2,000 ETL extraction at 1,745 ms (109,051,904-byte peak) and exact matching at 559 ms (2,000 candidates, 2,000 matched, 94,371,840-byte peak). A duplicate-heavy 100x100 composite-key case produced 10,000 candidates without truncation in 607 ms, classified all 100 AIM rows as `needs_review`, and peaked at 94,371,840 bytes. The 10,000+10,000 staged capacity case completed in 2,727 ms with a 92,274,688-byte peak. XLSX generation and reopening verification completed at 2,000 rows in 721 ms (55,261 bytes, 117,440,512-byte peak) and at 10,000 rows in 4,144 ms (163,577,856-byte peak). Repeated interleaved V1/V2 measurements on the same host showed no meaningful V2 regression; the composite Flight Number and Aircraft index was used without date-key post-filtering. These are local engineering measurements, not production service-level guarantees.

Remaining limitations are unchanged: lifecycle locking requires one application instance or workers sharing a filesystem; temporary workspaces are not durable without persistent storage; production Render performance and confidential operational-workbook acceptance require separate approval and verification.

## Previous matching policy V1

Acceptance matching is deterministic. It must not use an 80% threshold or any other similarity-score threshold.

### Normalization

- Flight number is the primary identifier and must match exactly after documented normalization of casing, surrounding whitespace, and presentation-only separators.
- Dates must be parsed into one canonical calendar-date representation without changing their business timezone.
- Aircraft registrations may normalize casing, surrounding whitespace, and presentation-only separators, but their underlying registration characters must remain unchanged.
- Original source values must be retained alongside normalized values for review and export traceability.

### Date policy

- Exact date: highest-priority candidate and eligible for automatic matching when every other automatic-match rule passes.
- Difference of one calendar day in either direction: Needs Review.
- Difference of two or more calendar days: excluded from candidate matching and treated as Unmatched unless another eligible candidate exists.

### Aircraft policy

- Aircraft is supporting evidence for candidate resolution.
- An aircraft discrepancy blocks automatic matching.
- A candidate with exact normalized flight number and an eligible date but differing aircraft remains available only for manual review.

### Automatic match

A pair is `Matched` automatically only when all of these conditions are true:

- normalized flight number is exact;
- date is exact;
- aircraft is exact;
- the candidate is unique on both the AIM and ETL sides; and
- there is no duplicate, conflict, or other ambiguity.

### Needs Review

A record is `Needs Review` when a plausible candidate exists but automatic confirmation is blocked, including:

- the date differs by exactly one day;
- the aircraft differs or is missing on either side;
- multiple AIM or ETL rows satisfy the same eligible candidate keys;
- duplicate flight records make the relationship non-unique; or
- source values require an operator decision after normalization and validation.

Review items must display the original and normalized flight number, date, and aircraft values from both sources. No review item may become confirmed without an explicit operator action. Confirmation must record which AIM row and ETL row were selected, the confirming user, and the confirmation time.

### Unmatched

A record is `Unmatched` when:

- no exact normalized flight-number candidate exists;
- all same-flight candidates differ by two or more calendar days;
- validation leaves no usable primary identifier; or
- all otherwise plausible candidates have already been uniquely assigned and no valid one-to-one relationship remains.

Unmatched records must never be silently paired or included as confirmed output.

## Future export contract

The future XLSX export must contain these columns in this exact order:

| Column | Header | Authoritative source |
| --- | --- | --- |
| A | `Dep.Date AIM` | Selected AIM row |
| B | `A/C AIM` | Selected AIM row |
| C | `Flight AIM` | Selected AIM row |
| D | `User Sign ETL` | Selected ETL row |
| E | `FlightLogNo ETL` | Selected ETL row |

ETL output values must come exclusively from the actual ETL row selected for the confirmed relationship. They must not be inferred from AIM data, copied from another candidate, or populated with placeholders. Missing source values remain blank.

Only deterministic automatic matches and explicitly confirmed manual matches are exportable. Export ordering must be stable and documented when the export phase is implemented.

## Security and compatibility

- All feature pages remain behind the existing `auth` and `active` middleware.
- Existing role checks, account controls, logout flow, API routes, and Work Order Matcher behavior remain unchanged.
- The original `/` route remains the Work Order Matcher for bookmark compatibility; `/work-order-matcher` is its explicit feature URL.
- Source workbooks and production record data must not be committed to the repository.

## Phase 02: workbook ingestion and mapping

Phase 02 accepts XLSX workbooks in separate AIM/ETL mode or as one combined workbook. Files are validated by extension, detected MIME type, XLSX readability, archive expansion, worksheet count, and worksheet dimensions. The default maximum is 25 MB compressed, 100 MB expanded, 10,000 archive entries, 30 worksheets, 250,000 rows, and 250 columns.

Workbooks are saved on the private Laravel `local` disk under server-generated UUID names scoped by user ID. Original names are display metadata only. Opaque references and lightweight inspection metadata live in the authenticated session; paths and workbook contents are never returned. References expire after 120 minutes. Replaced, removed, and mode-switched files are deleted immediately. Upload requests also delete up to 100 expired files, which provides bounded cleanup without workers. Render local storage is ephemeral and may disappear on restart.

Inspection uses PhpSpreadsheet 5.12 in read-data-only mode, loads only the selected worksheet, scans at most the first 20 rows for headers, and returns at most five raw data rows. Formula execution is not requested; cached values are used when available. Samples are escaped by the browser and truncated to 500 characters per cell.

Worksheet suggestions prefer exact reference names, then normalized names or a single role-relevant worksheet, then a sole worksheet. Ambiguity remains unresolved. Users can override worksheets and header rows. Columns are identified by Excel letters, so duplicate header labels remain distinguishable. Alias definitions live in `config/acceptance.php`; unique aliases are suggested while duplicates remain unresolved.

The validated Phase 03 configuration contract contains `upload_mode` plus AIM and ETL objects with `workbook_id`, `worksheet_id`, `header_row`, and canonical `columns`. AIM requires `departure_date`, `aircraft`, and `flight_number`. ETL requires `acceptance_date`, `aircraft`, `flight_number`, `user_sign`, and `flight_log_number`. The backend re-inspects each source, validates ownership and expiry, rejects missing/stale columns and duplicate assignments, and stores the validated contract in the session. It contains no extracted dataset, filesystem path, score, or matching result.

Authenticated, active-user, CSRF-protected and rate-limited endpoints are:

- `POST /acceptance-matcher/workbooks` — validate, privately store, and discover worksheets.
- `POST /acceptance-matcher/workbooks/{id}/inspect` — inspect a selected worksheet/header.
- `DELETE /acceptance-matcher/workbooks/{id}` — remove one owned temporary workbook.
- `DELETE /acceptance-matcher/workbooks` — reset Acceptance uploads and mappings.
- `POST /acceptance-matcher/mapping/validate` — authoritatively validate and retain the Phase 03 contract.

The production reference workbook was unavailable during Phase 02 and Phase 03. Tests use fictional workbooks generated with PhpSpreadsheet. Legacy XLS is intentionally unsupported. Hidden-sheet state is inspected and hidden sheets are excluded from automatic worksheet suggestions. Exceptionally complex XLSX structures remain subject to PhpSpreadsheet and the PHP 256 MB memory limit.

## Phase 03: extraction, normalization, and dataset preview

Phase 03 consumes only the server-validated mapping contract. Before extraction, the backend rechecks the active user, workbook ownership and expiry, worksheet/header selection, and mapped source columns. Upload replacement, workbook removal, workflow reset, and mapping changes delete and invalidate an existing extracted dataset.

Extraction is synchronous and sequential for the supported bounded workload. PhpSpreadsheet loads only the selected worksheet and mapped columns through a row-range read filter. Each source is processed in 500-row batches, records are written incrementally, and spreadsheet objects are disconnected after every batch. The defaults permit at most 10,000 physical data rows per source, 80,000 mapped cell positions, 25 seconds of extraction time, and 188 MiB of PHP allocation before a safe failure. These extraction limits are separate from the broader inspection limits and are configurable through the `ACCEPTANCE_EXTRACTION_*` environment values.

Every successful extraction creates a private, user-scoped SQLite database under Laravel's non-public `local` disk. The session retains only its opaque identifier, owner, private storage reference, expiry, summaries, and resource measurements. SQLite records and indexes support stable row identity, pagination, search, validation filtering, and duplicate filtering without loading the complete dataset. Failed extraction removes the database and SQLite auxiliary files. Datasets expire after 120 minutes and are also deleted when superseded or reset. Render storage is ephemeral, so datasets do not survive a service restart.

Record identifiers are SHA-256 values derived from the extraction ID, source role, worksheet ID, and physical row number. Each record preserves its role, workbook and worksheet metadata, physical row, header row, mapped cell references, raw scalar values, cell data types, number formats, safe displayed values, formula/cache indicators, original values, normalized values, validation issues, and duplicate state. Internal filesystem paths are never returned.

Normalization is intentionally conservative:

- Flight numbers and aircraft identifiers are trimmed and uppercased. Internal spaces, punctuation, and leading zeroes are retained.
- Numeric Excel dates are converted with the workbook calendar only when the cell number format is date-like.
- ISO calendar dates, ISO date-times with an explicit offset, `Y-m-d H:i:s`, `d M Y`, `d-M-Y`, and `M d, Y` text are accepted and reduced to `Y-m-d`.
- Numeric slash, dot, or hyphen dates such as `01/02/2026` are rejected as ambiguous rather than guessed.
- ETL User Sign and FlightLogNo values remain source display values; leading zeroes supplied as text or represented by a number format are retained.
- Formula expressions are not executed. A cached result is retained with a warning; a formula without a usable cached result is invalid.

Rows with no mapped values are counted as blank and are not stored. Missing or invalid dates, missing flight numbers, and spreadsheet errors are blocking errors. Missing aircraft and blank ETL User Sign or FlightLogNo are warnings. Repeated normalized `(flight number, date, aircraft)` combinations are retained and flagged within their own source role; repeated nonblank ETL FlightLogNo values are also retained and warned. They are never silently collapsed. Implemented machine-readable issue codes are `missing_date`, `invalid_date`, `ambiguous_date`, `missing_flight_number`, `missing_aircraft`, `missing_user_sign`, `missing_flight_log_number`, `cached_formula_value`, `spreadsheet_error`, `duplicate_source_record`, and `duplicate_flight_log_number`. Phase 03 does not compare AIM with ETL and does not assign matching classifications.

The preview API returns 25 records per page and supports source role, text search, validation status, and duplicate filters. The browser provides separate AIM and ETL tabs, extraction summaries, original-versus-normalized row display, and detailed source/cell inspection.

Phase 03 endpoints are authenticated, active-user protected, CSRF protected, and use the existing Acceptance processing rate limiter:

- `POST /acceptance-matcher/datasets` — revalidate the configuration and publish a complete private dataset.
- `GET /acceptance-matcher/datasets/{dataset}/records` — paginate, search, and filter one source role.
- `GET /acceptance-matcher/datasets/{dataset}/records/{record}` — inspect one owned record and its cell metadata.
- `DELETE /acceptance-matcher/datasets/{dataset}` — delete one owned temporary dataset.

The Phase 04 input contract consists of indexed AIM and ETL records with stable source IDs, original values, normalized date/aircraft/flight fields, row-level validation issues, and duplicate indicators. Phase 04 must ignore invalid records and continue to apply the matching policy documented above. No Phase 04 matching, confirmation, or Acceptance export behavior exists in Phase 03.

## Phase 04: deterministic matching

Phase 04 stores versioned matching runs, one result per extracted AIM record, and separately paginated ETL candidate evidence inside the existing private dataset SQLite database. A run is produced transactionally and becomes current only after every AIM classification and the global assignment-conflict pass succeed. A failed rerun rolls back without replacing the previous complete run. Re-extraction, workbook replacement, remapping, reset, expiry, or dataset deletion naturally invalidates its matching results with the dataset.

Candidate generation uses the indexed normalized flight number and limits valid ETL candidates to the AIM date plus or minus one calendar day. Aircraft is compared only after the exact-flight lookup. Candidate presentation order is deterministic: exact date/exact aircraft, exact date with aircraft discrepancy, one-day difference/exact aircraft, then one-day difference with aircraft discrepancy; ETL physical row and record ID break ties. A configurable maximum of 250 eligible candidates per AIM row prevents unbounded expansion.

An AIM row is automatically `matched` only for one exact-date, exact-aircraft ETL candidate without source duplicates, duplicated FlightLogNo, or a competing AIM assignment. Warning-only missing User Sign or FlightLogNo does not block that match. An eligible candidate with a one-day difference, aircraft discrepancy, missing aircraft, duplicates, multiplicity, or assignment conflict is `needs_review` and receives no selected ETL assignment. Invalid AIM rows, absent exact-flight candidates, invalid ETL-only candidates, or candidates outside the date window are `unmatched`. Every AIM row receives exactly one classification; ETL rows never inflate the classification summary.

Stable reason codes are separate from extraction validation issues: `exact_match`, `date_difference_one_day`, `aircraft_mismatch`, `missing_aircraft`, `multiple_exact_candidates`, `multiple_eligible_candidates`, `duplicate_aim_record`, `duplicate_etl_record`, `duplicate_flight_log_number`, `etl_assignment_conflict`, `no_exact_flight_candidate`, `date_outside_allowed_window`, `invalid_aim_record`, `no_valid_etl_candidate`, and `insufficient_matching_information`. The matching rule version is `acceptance-matching-v1`.

Phase 04 endpoints use the existing authenticated, active-user, CSRF, ownership, expiry, and Acceptance rate-limit boundaries:

- `POST /acceptance-matcher/datasets/{dataset}/match` — run or safely rerun deterministic matching.
- `GET /acceptance-matcher/datasets/{dataset}/matches` — retrieve the summary and paginated, searchable, classification-filtered AIM results.
- `GET /acceptance-matcher/datasets/{dataset}/matches/{result}` — retrieve result evidence and validation details.
- `GET /acceptance-matcher/datasets/{dataset}/matches/{result}/candidates` — retrieve paginated eligible ETL candidates in deterministic evidence order.

The Phase 05 contract provides stable matching-run, matching-result, AIM-record, and ETL-record identifiers; original and normalized values; selected ETL data for automatic matches only; reasons; date and aircraft evidence; duplicate flags; assignment conflicts; and candidate relationships. Phase 04 provides no endpoint that assigns, confirms, rejects, or exports a candidate.

## Later implementation phases

Phase 05 adds manual review and confirmation. Deterministic `matching_results` remain immutable; decisions live in private per-dataset SQLite `manual_confirmations` and append-only `matching_audit_events` tables. This history lasts only for the temporary dataset lifecycle and is not permanent enterprise audit retention.

The server accepts a current run ID, eligible ETL record ID, expected revision, and optional 500-character note. It derives the user and UTC timestamp, then uses an immediate SQLite transaction to revalidate the current run, original Needs Review state, candidate membership, source validity, exact normalized flight, ±1-day window, physical ETL availability, and nonblank FlightLogNo availability. Successful decisions retain original source values, classification, reasons, and evidence while exposing effective classification `matched`, method `manual`, and revision 2. Identical retries are idempotent; stale and conflicting retries do not mutate state.

Summaries reconcile `matched = automatically_matched + manually_confirmed` and `total_aim = matched + needs_review + unmatched`. Candidate responses include current availability. Reruns require explicit acknowledgement once confirmations exist; acknowledged successful reruns reset old review state, while failed reruns preserve the published run. Phase 05 does not reject, force, reassign, bulk-confirm, undo, or export.

For Phase 06, export-eligible rows are current-run automatic matches plus manual confirmations. Join the selected ETL snapshot and emit original AIM Dep. Date, A/C, Flight and selected ETL User Sign, FlightLogNo, preserving blanks and identifier formatting. Needs Review, Unmatched, stale runs, and unconfirmed selections are excluded. No Acceptance export endpoint or button is implemented in Phase 05.

## Phase 05.1 hardening

Rerun reset acknowledgement is bound to the exact current matching run and the authoritative manual-confirmation count. If either changes after a browser displays the warning, the server rejects the stale acknowledgement and requires refreshed state. Invalid workbook replacement uploads are validated and stored before the prior valid workbook is removed, preventing an invalid replacement from unnecessarily destroying the current upload.

Manual confirmation uses an application-styled native HTML dialog with modal background blocking, browser focus containment, Escape cancellation, explicit Cancel and Confirm Match actions, responsive comparison content, and server-error retention. The dialog displays original AIM and selected ETL values, source rows, ETL metadata, signed date difference, aircraft comparison, and availability. It closes as successful only after the server commits.

Confirmation and history responses resolve the stored reviewer user ID to a display name without exposing other account fields. The internal user ID remains authoritative. A missing or deleted account displays `Former or unavailable user`.

The Phase 05.1 synthetic separate-workbook browser test covers a Needs Review record, candidate selection, opening and cancelling the dialog without mutation, reopening, successful persistence, and the authoritative manually-confirmed counter. The actual operational reference workbook remains unavailable, and combined-workbook confirmation, genuinely overlapping processes, filesystem lifecycle locking, candidate selection across pages, and dedicated confirmation/storage benchmarks remain outstanding. Phase 06 readiness must therefore remain restricted until assignment concurrency and lifecycle races receive independent verification.

## Phase 05.2 lifecycle and integrity hardening

`AcceptanceDatasetLock` provides a shared, private local-filesystem `flock()` protocol keyed by the trusted owner ID and dataset UUID. Matching reruns, manual confirmations, export-readiness snapshots, and physical dataset deletion acquire the same exclusive lock before opening or mutating SQLite. Acquisition polls for up to three seconds, returns a controlled retry message on timeout, and releases in `finally`. Lock files are retained after dataset deletion so stale processes continue to coordinate on the same identity. SQLite `BEGIN IMMEDIATE` remains the inner assignment transaction. Lock ordering is always lifecycle lock followed by SQLite transaction; nested acquisition is avoided.

This locking model supports a single application instance or multiple PHP workers sharing the same local filesystem. It is not a distributed lock and does not establish safety across Render instances with independent filesystems.

The independent-process concurrency test boots two separate Laravel PHP processes, waits until both report ready through separate barrier files, releases both with one go file, and has them confirm the same ETL record for competing AIM results. The verified outcome is exactly one persisted confirmation, one successful confirmation audit event, one controlled loser, and reconciled counters.

`AcceptanceExportReadinessService` is a read-only, lifecycle-locked, paginated Phase 06 input contract. It unions only explicit current-run automatic assignments and persisted manual candidate selections. It returns original AIM departure date, aircraft, and flight plus original selected-ETL User Sign and FlightLogNo. It fails closed when effective Matched count differs from assignment count, AIM or ETL assignments are duplicated, or a nonblank FlightLogNo is duplicated. It does not expose an HTTP endpoint and does not generate an export file.

The review workspace keeps only the stable selected ETL record and optional note in in-memory review state while paging candidates. It restores the radio state when that candidate's page is revisited, displays a compact selected-candidate summary, supports clearing selection, and still revalidates availability on the server at confirmation.

Remaining Phase 05.2 gaps are genuine overlap tests for duplicate FlightLogNo, identical/conflicting retries, rerun/deletion/replacement orderings; server-bound acknowledgement for every destructive source action; combined-workbook and refresh browser journeys; dedicated theme assertions; and dedicated confirmation/storage benchmarks. These prevent an unrestricted Phase 06 readiness declaration.

## Phase 05.3 state-bound source replacement

New datasets carry a `source_revision` derived from their validated mapping and workbook identities. Matching run metadata exposes a `review_state_revision` derived from the current run and the ordered confirmation IDs, ETL assignments, and confirmation timestamps. This is stronger than confirmation count alone: replacing one confirmation with another changes the revision even when the count is unchanged.

Workbook replacement uses staged publication. The incoming XLSX is validated and stored without touching the current workbook. When reviewed data exists, the server then acquires the existing dataset lifecycle lock and validates an acknowledgement bound to the requested action, source slot, dataset ID, current run ID, source revision, and exact review-state revision. Only then does it publish the staged workbook, remove the superseded workbook, invalidate the dataset, and clear mapping state. A stale acknowledgement deletes only the staged upload and preserves the authoritative workbook, completed run, and confirmations.

The current action identifier is `replace_workbook:{slot}`. Other destructive endpoints still require migration to the same universal acknowledgement contract before Gate A can pass. The frontend includes the authoritative state fields when replacing a workbook and shows the affected confirmation count before proceeding.

## Phase 05.4 Gate A integrity closure

Phase 05.4 supersedes the earlier dataset-UUID lock identity. Acceptance lifecycle operations now use one retained private `workspace.lock` per trusted server-side owner ID. The stable workspace identity survives dataset replacement and coordinates source replacement/removal, reset, mapping changes, re-extraction, deletion, matching reruns, confirmations, and export-readiness reads. Within one PHP process the container-scoped lock is safely reentrant; acquisition order remains workspace filesystem lock followed by SQLite transaction. Acquisition is bounded by `acceptance.lifecycle_lock_timeout_seconds`, release occurs in `finally`, and lock files are not deleted. Destructive validation releases its PDO read connection before physical SQLite removal so Windows cannot report success while retaining an open database file.

The authoritative destructive acknowledgement contains the intended action, `acceptance:{ownerId}` workspace identity, dataset ID, completed run ID, dataset source revision, and exact review-state revision. Mapping changes and re-extraction additionally bind the target configuration SHA-256 revision. Validation occurs after acquiring the workspace lock and immediately before mutation. Missing, stale, wrong-action, wrong-workspace, wrong-dataset, obsolete-run, obsolete-source, obsolete-review-state, and mismatched-target acknowledgements fail without changing the workbook, dataset, run, confirmations, audit history, or effective counters.

Actual authenticated HTTP tests cover AIM, ETL, and combined workbook replacement; workbook removal; workspace reset; worksheet selection; header-row selection; column remapping; dataset re-extraction; explicit dataset deletion; and matching rerun. Replacement tests use real staged XLSX uploads and verify rejected staging cleanup. The completed endpoint matrix contains 11 tests and 557 assertions.

Concurrency verification uses independently bootstrapped PHP processes and separate SQLite connections. Collision workers signal readiness through individual files and begin from a shared barrier. Four verified cases cover one physical ETL record, duplicate nonblank FlightLogNo across physical ETL records, simultaneous identical confirmation, and different candidates for one AIM result. Final state always contains one confirmation and one successful audit event; the identical retry returns an idempotent response.

Ordered lifecycle workers acquire the real workspace lock, emit a `held` checkpoint, wait while a competitor emits an `attempted` checkpoint, and proceed only after an explicit release file. Both orderings are verified for confirmation versus matching rerun, deletion, replacement, remapping, re-extraction, and workspace reset. The 12 cases verify stale acknowledgement/run rejection, current run identity, confirmation/audit integrity, obsolete dataset removal, and absence of SQLite journal, WAL, or shared-memory artifacts. These are local process/filesystem tests, not production Render deployment tests.

`AcceptanceExportReadinessService` reads and reconciles rows while holding the same workspace snapshot lock. Only current-run automatic assignments and persisted manual assignments are eligible. It fails closed for assignment-count differences, duplicate physical AIM/ETL assignments, duplicate nonblank FlightLogNo, expired datasets, and inconsistent state. Original AIM values and actual selected ETL metadata remain authoritative; leading zeroes and blank metadata are preserved.

The supported topology is one application instance or multiple PHP workers sharing the same persistent filesystem. Ephemeral storage removes workspaces on restart. Local `flock()` does not coordinate multiple Render instances with independent filesystems and must not be represented as distributed coordination.

## Phase 05.5 Gate B closure

Gate B is complete for the locally verified single-instance/shared-filesystem topology. B1 verified combined-workbook confirmation; B2 candidate pagination and stable selection; B3 authoritative workspace restoration; B4 assignment-conflict feedback; B5 destructive-action browser protection; B6 all 40 manual-confirmation decision scenarios; B7 light/dark rendering and measured contrast; and B8 responsive, keyboard, modal, and mobile workflow behavior.

B8 exercised 1440x900 desktop, 1280x800 laptop, 768x1024 tablet, 390x844 mobile, and 360x800 small-mobile viewports. The real authenticated mobile journey uploaded and mapped a combined workbook, extracted and inspected AIM/ETL records, ran matching, selected a candidate by keyboard, cancelled and completed confirmation, reconciled counters and provenance, cancelled the destructive warning, and restored the reviewed workspace after refresh. Browser geometry checks found no page-level horizontal overflow; wide evidence tables remain intentionally scrollable inside their containers. Native dialogs now establish initial focus and explicitly wrap Tab/Shift+Tab within the active modal. Mobile action rows stack without clipping.

B7 measured a lowest ordinary-text contrast ratio of 4.59:1. B8 retained light/dark behavior and verified visible focus, accessible control and dialog names, text status communication, 24px minimum tested action targets, Escape cancellation, focus restoration, loading communication, and 200% root-font reflow. These are automated Chromium accessibility checks, not comprehensive assistive-technology testing or a WCAG certification.

Synthetic screenshot evidence is generated under the ignored `test-results/b7/` and `test-results/b8/` directories. B8 artifacts cover desktop/tablet results, mobile upload/mapping, mobile results, candidate comparison, confirmation and destructive dialogs, small-mobile confirmation, dark review, and visible keyboard focus.

Final Gate B regression on 2026-12-15 passed: the full Laravel suite completed 263 tests and 2,496 assertions under a 256 MB PHP memory limit; the combined Acceptance and Work Order Matcher browser suite completed 29 tests; frontend tests completed 8 tests; the production Vite build, Laravel Pint, syntax checks, and `git diff --check` passed. Gate A remains closed by its destructive HTTP matrix, independent-process assignment collisions, ordered lifecycle races, authenticated HTTP lifecycle races, workspace bootstrap, and export-readiness integrity coverage.

Gate C may begin as the next separately authorized work package. Gate B does not establish distributed multi-instance locking, production Render verification, comprehensive assistive-technology compatibility, or Acceptance XLSX export readiness.

### Phase 05.4 authenticated HTTP race closure

The final eight lifecycle races use a test-only independently bootstrapped Laravel HTTP worker. Each worker enters the real HTTP kernel with an encrypted Laravel session cookie, a shared file-backed session, an active authenticated user stored in a shared test SQLite database, and an independent database connection. Requests traverse the production web middleware, authentication and active-user checks, routes, Form Requests, controllers, session middleware, and lifecycle services. Workbook replacement uses a real multipart XLSX upload. No test route or production synchronization endpoint exists.

The worker decorates the same production `AcceptanceDatasetLock` binding only to emit deterministic `held` and `attempted` checkpoint files and await an explicit release file. Confirmation-first and HTTP-mutation-first orderings are verified for combined workbook replacement, remapping, re-extraction, and workspace reset. Rejected operations return conflict responses, preserve the current session/workbook/configuration/dataset/run/confirmation/audit state, reconcile counters, and remove rejected staged uploads. Successful operations publish the intended session state, invalidate and physically remove the obsolete dataset, reject old-run confirmations, and leave no journal, WAL, or shared-memory artifacts. Re-extraction additionally verifies that a new dataset identity and accessible extracted records are published. Reset verifies that Acceptance session keys are removed while the authenticated user session remains.

Together with the existing rerun and explicit-deletion orderings, all 12 ordered lifecycle cases now execute with real lock-holder evidence; the eight source-lifecycle cases execute complete authenticated HTTP mutations. All four independent-process assignment collision cases also pass. Gate A is therefore closed for the verified single-instance/shared-filesystem topology. This is local automated verification only: it does not prove distributed coordination across Render instances with independent filesystems and is not a production Render concurrency test.

## Phase 05.6 Gate C performance verification

Gate C uses deterministic fictional SQLite datasets and production Acceptance services under `php -d memory_limit=256M`. Fixture construction is outside measured intervals; operation timing uses `hrtime(true)`. Repeatable confirmation, candidate, summary, history, retry, conflict, export-readiness, and workspace-bootstrap scenarios use 30 or more samples and report minimum, median, P95, and maximum latency. The local environment was Windows 11 Home 64-bit on a 13th Gen Intel Core i5-13420H (8 cores, 12 logical processors), PHP 8.3.30, Laravel 13.44.1, PHPUnit 12.5.45, and PhpSpreadsheet 5.12.0. These measurements are local engineering evidence, not Render service-level guarantees.

Extraction measured 47 ms / 75,497,472 bytes at 100+100 rows, 156 ms / 88,080,384 bytes at 500+500, and 845 ms / 96,468,992 bytes at 2,000+2,000. The respective SQLite files were 393,216, 1,921,024, and 7,602,176 bytes. Exact matching measured 10, 50, and 213 ms at the same sizes. The 100x100 duplicate-heavy case created 10,000 bounded candidates in 250 ms; unmatched-heavy 500+500 completed in 38 ms; the competing-assignment case completed in 12 ms. First-page matching-result retrieval remained below 9 ms.

Manual confirmation used 100 distinct successful confirmations at every required size. At 100, 500, and 2,000 records per source, confirmation median/P95/maximum latency was 4.076/5.020/6.006 ms, 5.496/6.648/7.380 ms, and 11.506/13.017/20.908 ms. Summary P95 was 3.045, 3.172, and 7.451 ms; single-result history P95 was 1.258, 1.432, and 1.472 ms. Identical retry latency was 2.481, 3.191, and 6.586 ms. Peak PHP memory in this benchmark group was 50,331,648 bytes.

Candidate retrieval was measured for 1, 5, 30, and 249 candidates with the existing 25-row pagination. P95 latency was 1.169, 1.593, 2.069, and 4.288 ms respectively; returned pages never exceeded 25 rows and retained physical ETL identifiers and deterministic order. At 2,000 records, export-readiness page P95 was 39.170 ms and authenticated workspace bootstrap P95 was 17.182 ms. Bootstrap did not rerun extraction or matching and did not mutate confirmations or audit history.

Thirty-sample conflict measurements produced P95 values of 1.566 ms for identical retries, 1.487 ms for physical ETL conflicts, 1.428 ms for duplicate nonblank FlightLogNo conflicts, 1.505 ms for stale revisions, and 1.419 ms for stale destructive acknowledgements. The final state remained one confirmation and one successful confirmation audit event. Uncontended nested/reentrant lifecycle locking had a 1.160 ms P95. A deliberately held real workspace lock produced a controlled timeout in 124.484 ms with a 100 ms test timeout, after which acquisition succeeded, verifying release and continued usability. The established independent-process Gate A tests remain the authority for deterministic cross-process collision and ordering behavior. Local `flock()` still requires a shared filesystem.

SQLite storage at 2,000 records per source grew from 5,775,360 bytes after one confirmation to 5,783,552 after 10, 5,844,992 after 50, and 5,939,200 after 100. Page size was 4,096 bytes; page count grew from 1,410 to 1,450; freelist remained zero. Logical confirmation and successful audit-event counts were exactly 1/1, 10/10, 50/50, and 100/100. Identical retries and rejected conflicts did not grow either logical table. No persistent WAL, journal, or shared-memory contract was introduced.

Staged exact-match capacity verification completed at 5,000+5,000 rows in 1,268 ms with a 14,458,880-byte SQLite file, and 10,000+10,000 rows in 1,175 ms with a 28,831,744-byte file. Peak PHP memory was 56,623,104 bytes, below the 188 MiB application threshold and 256 MB process limit. A workload exceeding the configured candidate expansion limit was rejected rather than truncated. The configured extraction maximum remains 10,000 rows per source, so 10,000 is the maximum locally benchmarked capacity; 2,000 remains the recommended previously verified operational workload pending production Render measurement.

All proposed local targets passed: extraction and matching stayed inside 25 seconds; confirmation, retry, and conflict P95 stayed below 1,000 ms; candidate, summary, audit-history, and export-readiness P95 stayed below 500 ms; workspace bootstrap P95 stayed below 1,000 ms; measured peak memory stayed below both applicable limits. No production bottleneck or business-rule defect was demonstrated, so production services and indexes were unchanged. Final regression completed 269 Laravel tests with 3,912 assertions, 29 browser tests, and 8 frontend tests without failures or skips; the focused Gate A/B integrity group completed 75 tests and 1,198 assertions. Production build, Pint, PHP/JavaScript syntax, and `git diff --check` passed. The operational `etl_acceptance (1).xlsx` was not present in the authorized workspace; confidential-workbook compatibility and production Render performance remain unverified. Gate C is PASS for the verified local topology. Phase 06 is the next separately authorized work package; Gate C does not itself implement or expose Acceptance XLSX export.

## Phase 06: secure Acceptance XLSX export

Authorized active users can download `acceptance-matches.xlsx` from the current owned Acceptance workspace after deterministic matching produces at least one effective match. The authenticated `GET /acceptance-matcher/datasets/{dataset}/export` endpoint does not accept client-supplied rows. It obtains one lifecycle-locked, current-run snapshot from `AcceptanceExportReadinessService`, rechecks assignment counts and uniqueness, and fails closed for missing runs, expired or unowned datasets, inconsistent assignments, duplicate physical assignments, duplicate nonblank FlightLogNo values, empty exports, or exports beyond the configured 10,000-row source limit.

The workbook contains exactly `Dep. Date`, `A/C`, `Flight`, `User Sign`, and `FlightLogNo`. AIM values come from the original AIM snapshot and ETL metadata comes from the actual automatically selected or manually confirmed ETL snapshot. Needs Review, Unmatched, unconfirmed selections, rejected attempts, and superseded runs are excluded. All five data columns are written as explicit Excel strings, preserving leading zeroes, source date presentation, punctuation, blank optional metadata, and formula-like text without executing it as a formula. The sheet freezes the header, applies an autofilter, and contains no internal IDs, paths, review provenance, scores, classifications, or matching evidence.

The Acceptance results workspace exposes an accessible Export Excel control only after the authoritative matched count is nonzero. It reports preparation, failure, and download status through the existing live status region and preserves light, dark, responsive, and keyboard behavior. The Work Order Matcher export endpoint and eight-column workbook remain unchanged.

## Phase 07: local release-candidate verification

Phase 07 closed the remaining local Phase 06 verification gaps. Reopened XLSX files contain exactly five columns (`Dep. Date`, `A/C`, `Flight`, `User Sign`, `FlightLogNo`), one worksheet, deterministic AIM-record ordering, and explicit text cells. Tests preserve source date presentation, aircraft formatting, leading zeroes, long numeric-looking identifiers, punctuation, internal spaces, blank ETL metadata, and values beginning with `=`, `+`, `-`, or `@`. Exported cells contain no formulas or generated hyperlinks. Automatic and manual assignments are included; unresolved, unconfirmed, superseded, duplicated, inconsistent, expired, deleted, unauthorized, and empty states fail closed or are excluded by the authoritative readiness contract.

The authenticated active-user download now explicitly returns `Cache-Control: private, no-store`, `Pragma: no-cache`, MIME, attachment, and `nosniff` headers. A controlled generation failure returns a sanitized response without disclosing a private path. The endpoint remains read-only: repeated exports leave the SQLite dataset byte-for-byte unchanged. XLSX output is streamed from an in-memory spreadsheet directly to `php://output`; production creates no export file on local or public storage, so there is no server-side export artifact to share or abandon. The spreadsheet is disconnected after streaming. An interrupted client transfer can receive a partial download, but it cannot leave a production export file because none is created.

Independent PHP processes verified both lock orderings for export against manual confirmation, matching rerun, combined-workbook replacement, dataset deletion, and workspace reset. Every result was one coherent before/after snapshot or a controlled rejection after invalidation; stale export requests did not recreate removed SQLite datasets. This continues to rely on the retained owner-scoped local filesystem lock and is supported only for one application instance or PHP workers sharing the same filesystem.

Dedicated mixed automatic/manual XLSX measurements under `php -d memory_limit=256M` produced: 100 rows in 34 ms (9,118 bytes), 500 in 186 ms (18,899 bytes), 2,000 in 588 ms (55,261 bytes), 5,000 in 1,464 ms (127,047 bytes), and 10,000 in 3,149 ms (246,981 bytes) during the final full-suite run. Readiness/generation are included in those totals. Peak process memory reached 163,577,856 bytes at 10,000 rows, and every benchmark artifact was removed. The configured and locally verified XLSX maximum is 10,000 eligible rows; 2,000 remains the recommended operational workload until Render measurement.

Final local regression on 2026-12-15 passed 288 Laravel tests with 4,162 assertions under 256 MB, 128 Acceptance-filtered tests with 3,158 assertions, 29 Playwright browser tests, and the existing frontend suite. Gate A lifecycle and collision coverage, Gate B's eight work packages, Gate C performance coverage, Work Order Matcher behavior, production Vite compilation, Pint, syntax checks, and diff validation remain release gates. The operational `etl_acceptance (1).xlsx` was not present in the authorized workspace, so confidential real-workbook acceptance remains an external dependency.

### Phase 08 release-readiness checklist

- Review the final repository diff and exclude operational XLSX files, runtime SQLite datasets, screenshots, logs, populated environment files, and credentials.
- Provision `APP_KEY`, `APP_URL`, initial administrator credentials, and the documented processing limits without committing secrets.
- Install locked Composer and npm dependencies, run database migrations, and generate production Vite assets.
- Confirm PHP 8.3, required PhpSpreadsheet extensions, ZIP and SQLite support, private storage permissions, and the 256 MB PHP limit.
- Confirm encrypted secure database sessions, file cache/limiter behavior, logging to stderr, and one-instance/shared-filesystem topology.
- Confirm Render's storage persistence expectations. The current configuration has no persistent disk declaration; application replacement, restart, or redeployment may remove local workbooks and Acceptance SQLite workspaces.
- Use `/health` for the service health check, then perform authenticated Work Order Matcher and Acceptance Matcher smoke tests after deployment.
- Perform confidential real-workbook user acceptance and production XLSX download/reopen verification without recording source values.
- Verify production latency and memory at the recommended 2,000-row workload before raising the operational limit.
- Prepare rollback by retaining the prior deploy/image and database backup procedure; do not treat ephemeral Acceptance workspaces as durable records.

Phase 07 establishes local release-candidate readiness only. It does not certify Render performance, persistent workspace survival, distributed multi-instance locking, comprehensive assistive-technology compatibility, or operational-workbook acceptance. Those checks remain for Phase 08 deployment preparation and production validation.

## Phase 08A: release preparation and deployment readiness

Phase 08A is preparation only. No commit, push, Render configuration change, migration, or deployment has been performed. The release base is local `main` at `4c24035d00c0f65228159bfb27607c0400840d0d`; `origin` is the intended GitHub repository and `legacy` is retained only as a historical remote. Pushing `main` may trigger Render automatically and therefore requires explicit Phase 08B approval of the branch, file scope, commit, and deployment effect.

### Proposed release scope

The proposed release includes the Acceptance controllers, requests, services, configuration, views, JavaScript, shared shell and styling changes, routes, application provider changes, Render limits, Vite entry configuration, synthetic fixture generator, Acceptance unit/feature/browser tests, lifecycle test workers, `composer.lock` security updates, and this document. The existing Work Order Matcher view change belongs in scope because it integrates the shared shell while its business rules remain unchanged.

Exclude the unrelated untracked `Work_Order_Matcher_Client_Walkthrough.docx` unless the user explicitly approves it. Also exclude `.env`, local SQLite databases, operational XLSX files, `storage/app/private` workbooks/datasets/locks/reference data, sessions, logs, `test-results`, Playwright reports, build output, vendor modules, and node modules. Do not use `git add .`; Phase 08B must stage an explicit reviewed path list.

The proposed commit is one cohesive feature commit, `feat: add Acceptance Matcher workflow and secure XLSX export`, including the reviewed dependency lock correction. The proposed Phase 08B sequence is to create a release branch from the current reviewed base if desired, stage only the approved paths, inspect the staged diff, commit, and push the explicitly approved branch to `origin`. No command should be executed until the user confirms whether Render deploys from that branch.

### Security and dependency readiness

The local `.env`, runtime SQLite databases, private Acceptance workspaces, locks, logs, and browser artifacts are ignored and are not tracked. A tracked-file signature scan found no private key, GitHub token, AWS access-key, or populated Laravel application-key pattern. Synthetic fixtures contain fictional data. The operational workbook was not found and must never be committed.

The Phase 08A audit initially found runtime advisories in the locked Laravel, PDFParser, Carbon, and Guzzle versions. The lock was conservatively updated within existing Composer constraints to Laravel 13.46.0, PDFParser 2.15.0, Carbon 3.15.2, Guzzle 8.7.0, and compatible transitive packages. `composer audit --locked` and `npm audit --omit=dev` now report no advisories. No dependency was added and `composer.json` was unchanged.

### Production configuration and topology

Render is configured as one free Docker web service using `serversideup/php:8.3-fpm-nginx`, port 8080, and `/health`. The image installs `gd`, `mbstring`, and `zip`; Composer platform checks additionally verify PDO/SQLite, XML, OpenSSL, JSON, and the remaining locked requirements. Node 24 builds Vite assets in a separate stage. Startup requires a persistent `APP_KEY`, rejects enabled debug mode, prepares a private upload directory, creates the configured SQLite file, runs `php artisan migrate --force`, optionally seeds the initial administrator when all three administrator variables are supplied, caches Laravel configuration/routes/views, then starts PHP-FPM and Nginx. The configured memory limit is 256 MB, request timeout 120 seconds, upload limit 25 MB, post limit 27 MB, and one uploaded file per request.

The required topology is exactly one Render application instance. Multiple PHP-FPM workers inside that instance share its filesystem and can coordinate through `flock`; independent Render instances with separate filesystems are unsupported. Horizontal scaling must remain disabled unless a future phase introduces and verifies distributed coordination.

No persistent disk is declared. The application SQLite database, database-backed sessions, file cache/limiter, uploaded workbooks, extracted Acceptance SQLite datasets, and lifecycle locks therefore live on the instance's ephemeral filesystem. A browser refresh on the same running instance restores current session state; logout removes access but does not itself promise immediate physical workspace deletion; dataset expiry causes controlled rejection and bounded cleanup; restart, instance replacement, and redeployment may remove accounts, sessions, workspaces, and locks. The initial administrator can be recreated at startup when its three secrets are configured, but other user accounts are not durable. Persistent accounts or cross-redeploy workspace survival would require an approved persistent disk or external services, which may change cost and remains a user decision.

The streamed XLSX response is compatible with this topology: it uses `php://output`, produces no persistent export artifact, sends the exact five-column workbook with attachment/MIME/no-store headers, and is bounded by 10,000 rows, 256 MB, and the 120-second request limit. Production debug display is off, preventing HTML warnings from being intentionally emitted into binary responses.

### Production environment checklist

| Setting | Purpose | Requirement |
| --- | --- | --- |
| `APP_ENV=production`, `APP_DEBUG=false` | Production behavior and safe errors | Required; non-secret values are declared by Render. |
| `APP_KEY` | Encryption, cookies, and encrypted sessions | Required persistent secret; configure manually and never rotate casually. |
| `APP_URL` | Canonical production URL | Required manual Render value after the public URL is known. |
| `INITIAL_ADMIN_NAME`, `INITIAL_ADMIN_EMAIL`, `INITIAL_ADMIN_PASSWORD` | Idempotent initial administrator seeding | Required together for first access on ephemeral SQLite; values are manual secrets. |
| `DB_CONNECTION=sqlite`, `DB_DATABASE=/var/www/html/database/database.sqlite` | Users, migrations, sessions, jobs, and cache tables | Declared; ephemeral without a disk. |
| `SESSION_DRIVER=database`, `SESSION_ENCRYPT=true`, `SESSION_SECURE_COOKIE=true` | Encrypted HTTPS sessions | Declared; sessions disappear with the SQLite file. |
| `CACHE_STORE=file`, `CACHE_LIMITER=file` | Cache and throttling | Declared; single-instance and ephemeral. |
| `LOG_CHANNEL=stderr`, `LOG_LEVEL=warning` | Render log collection without local durable logs | Declared. |
| `FILESYSTEM_DISK=local` | Private workbooks and datasets | Declared; ephemeral and not shared between instances. |
| `PHP_MEMORY_LIMIT=256M` | Enforced PHP memory ceiling | Declared in Render and Docker image. |
| PHP/Nginx upload and timeout variables | Align proxy, PHP, and application processing bounds | Declared as 25/27 MB and 120 seconds. |
| `WOM_*` and `ACCEPTANCE_*` variables in `render.yaml` | Existing processing, rate, row, cell, memory, and time limits | Declared; retain current values for initial deployment. |

The four permanent migrations are the standard users, cache, and jobs tables plus the existing role/active-user migration. Acceptance Matcher adds no permanent application migration; its extracted data remains in temporary private SQLite workspaces. Startup already runs the safe production procedure `php artisan migrate --force --no-interaction --no-ansi`. Never use `migrate:fresh`, `db:wipe`, or a destructive migration command in production.

### Rollback and production validation plan

Before Phase 08B, record the currently deployed Render commit from the authorized dashboard or deployment metadata; it is not available from local configuration alone. Keep that immutable commit SHA as the rollback target. If deployment fails, redeploy the previous SHA or revert the feature commit and push only after approval. No Acceptance migration needs reversal. A redeploy or rollback may discard all ephemeral sessions and Acceptance workspaces, so users must retain source workbooks and be told to sign in, upload, and rematch again. After rollback verify `/health`, login/inactive-user restrictions, Work Order PDF/XLSX extraction, matching/confirmation/rejection/export, navigation, and absence of Acceptance route errors.

Production smoke testing must begin with fictional small fixtures: health and authentication, shared navigation, themes/mobile layout, complete Work Order processing/export, separate and combined Acceptance upload/mapping/extraction/matching/review/confirmation/destructive protection/restoration/export, exact reopened five-column XLSX, leading-zero preservation, and unresolved exclusion. Measure upload, extraction, matching, candidate retrieval, confirmation, bootstrap, and export. Attempt the recommended 2,000-record workload only after small scenarios remain healthy; do not begin at 10,000.

Operational acceptance is a separate Phase 08C activity. Obtain the authorized workbook through an approved channel, inspect worksheets and headers locally, confirm AIM/ETL mappings, validate extraction and normalization, review representative automatic and manual decisions, reopen the exported workbook, compare it privately against source records, and obtain authorized reviewer approval. Never expose operational values in GitHub, screenshots, deployment logs, or public reports.

Docker Desktop was unavailable during Phase 08A, so the production image and `docker/verify/container-smoke.sh` could not be executed locally. Render deployment, automatic-deploy linkage, persistent-storage decisions, real-workbook acceptance, and production smoke/performance results remain external Phase 08B/08C gates.
