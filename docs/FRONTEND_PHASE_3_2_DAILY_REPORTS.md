# Frontend Phase 3.2 — Daily Site Reports

See the [S5 final acceptance report](S5_FINAL_ACCEPTANCE_REPORT.md) for consolidated verification and the outstanding browser and deployment gates.

Date: 2026-10-28

## Architecture and routes

The module lives in `frontend/src/features/daily-reports` with API, identity-scoped TanStack Query hooks, Zod contract, shared feature components, pages, utilities, and tests. Lazy workspace routes are `/daily-reports`, `/daily-reports/new`, `/daily-reports/:id`, and `/daily-reports/:id/edit`. Detail/edit links retain `?project={id}` because Laravel exposes only nested report resources.

The sidebar uses `site_reports.view`. Create, edit, delete, submit, review, and visibility controls combine exact effective permissions with known policy state for presentation; Laravel remains authoritative.

## Actual Laravel contract

All operations are under `/api/v1/projects/{projectId}/daily-reports`. Supported methods are list, create, show, update, delete, submit, review, and visibility update. List filters are title search, exact date, date range, status, server sorting, and pagination. There is no company-wide list or report-summary API.

Supported report content: report date, title, completed work, work in progress, issues, delays, delay reason, weather conditions, general notes, progress percentage, and workforce rows. Workforce uses the nine backend categories and nonnegative integer counts; Laravel computes `total_workers_present`. Server-owned tenant, project, workflow, visibility, and audit fields are never submitted.

Report date is required but has no backend past/future restriction. One non-deleted report per project/date is enforced. Attachments are not part of the report contract; site photos remain a separate module.

## Experiences and workflow

- Company administrators can select authorized projects, monitor report history, edit draft/changes-required reports, review another creator's submitted report, publish approved reports to clients, and soft-delete when their effective permissions allow it.
- Assigned supervisors can list/create reports for assigned projects, edit their own draft or changes-required reports, and submit them. Backend project policy rejects unassigned projects and editing another supervisor's report.
- Assigned clients receive read-only access to approved reports explicitly marked client-visible. Laravel filters list/detail access and suppresses review fields.
- Project details show the five most recent authorized reports, create/view-all actions, and direct report links without fetching reports for other projects.

## Security and cache isolation

Query keys include authenticated company ID, user ID, and project ID. Authentication already clears protected caches on logout/identity change. Mutations invalidate daily-report, project, and dashboard namespaces. Browser payloads never contain `company_id`, and nested project/report IDs are revalidated by Laravel tenant and project policies. Normalized 401/403/404/422/server errors are shown without raw exception output.

## Dashboard integration

No report widget was added. The backend provides neither reliable company-wide metrics nor a cross-project recent-report endpoint, and calculating them from paginated project lists would be misleading.

## Verification

- ESLint: passed.
- Vitest maintained suite: passed, 15 files / 40 tests. New coverage verifies list data/states/filter controls/presentation permissions and the report/workforce schema.
- Vite production build: passed, 624 modules. Main JS 464.67 kB raw / 148.44 kB gzip; CSS 30.38 kB raw / 6.32 kB gzip. Report routes are lazy chunks.
- Laravel `DailySiteReportsTest`: passed, 15 tests / 95 assertions using the isolated test environment.
- Full browser/device/screen-reader QA: not tested.

## Known limitations

- `/daily-reports` must select one project; company-wide history and summary cards are blocked by the missing backend endpoints.
- A report URL needs its project query parameter because the backend has no global report lookup route.
- Submitted/approved reports are intentionally locked by backend policy.
- Dashboard reporting widgets are blocked by missing accurate aggregate APIs.
- Site photos and attachments are outside Phase 3.2.

## S5 directory update

The current directory uses the cross-project report collection. Title search is debounced and can also be submitted immediately. Project, workflow status, and date range filters and server pagination are reflected in the URL. Clear filters resets the directory to page one. During an internal filter or page transition, the previous rows can remain visible while the next page loads, with row actions and pagination suspended.

The compact collection provides title and summary, project, report date, workforce count, workflow status, and internal creator attribution. It omits progress and publication visibility and accepts no publication filter. The directory uses the compact response without per-report lookups. Client accounts, including mixed-role clients, receive a read-only directory without the creator column. View opens the project-scoped detail route. Internal edit and delete actions use the existing workflow and confirmation components.

## S5 structured report form

Create and edit use the same sectioned form and the existing draft create and PATCH endpoints. The form includes temperature in Celsius, workforce hours, work activities, materials, safety notes, visitor notes and report progress. Draft workforce totals use integer hundredths of an hour. A positive worker count with missing hours makes the total unknown. The saved report response owns the persisted totals.

Activity selectors use the existing project phase and task APIs. Selecting a task uses its current phase, and changing the phase clears an incompatible task. Existing references are preserved when unrelated fields change. Captured names remain visible when permitted, and rows with restricted references are retained. Material choices use the active catalog and eligible units. Existing rows display the saved material name and unit even after retirement. Reporting materials creates no stock movement.

Edits send dirty scalar fields and complete replacement rows only for changed collections. The serializer omits server-controlled totals, snapshot fields, unchanged activity reference keys and the materials collection for users without catalog access. Laravel validation errors remain attached to their field paths, including report date and indexed rows.

## S5 draft autosave and recovery

The create and edit forms share one save coordinator. Local recovery is debounced by 500 ms and expires after seven days. Server autosave waits three seconds after edits and validates before using the existing draft create or PATCH endpoint. Manual saves use the same coordinator. It takes a new snapshot for each save, retains edits made while a request is in flight, and reconnects newly assigned activity IDs to the correct local rows.

An initial draft creation moves to the edit route when permitted. The route carries the report identity, while pending edits transfer in memory and in scoped local recovery. If a create may have committed before the connection was lost, the form checks the original project and date before permitting an explicit retry. A matching report stays separate from the local draft until the user reviews it. The API does not expose an idempotency key.

Recovery stores a whitelist of editable fields and comparison metadata under the company, user, project and report or new-draft identity. Restore is opt-in. If the server record changed, the form restores only the locally changed fields for review and requires a manual save. Logout, account changes, expiry and successful synchronization clear applicable records. Storage failure leaves the live form usable and displays that recovery is unavailable.

The form warns before document unload and normal link or Cancel navigation with unsynchronized changes. Browser history transitions use synchronous local recovery because the workspace uses BrowserRouter. Connectivity events can resume eligible autosaves. Server validation pauses unchanged requests, and access failures stop server saving. The coordinator exposes a flush operation for later submission integration.

## S5 submission and review

Submit and resubmit from the detail screen open the existing editor's confirmation. The editor waits for any active autosave, validates the current form, and flushes remaining changes before calling the existing submit endpoint for the same report. It blocks automatic and manual saves during the final transition. On success the detail screen uses the server status and current feedback, and synchronized recovery is cleared.

The review dialog requires trimmed feedback when requesting changes and maps invalid review notes back to the input. Combined publication starts off whenever the dialog opens or the decision changes. Only eligible reviewers with publication authority can opt in. The separate publish and unpublish actions each ask for confirmation and preserve approved status.

Successful workflow actions refresh the report, its project and cross-project collections, scoped history, and associated photos. Dashboard report previews share the cross-project collection keys. Clients, including users with both client and internal roles, receive read-only controls.

## S5 report details and exports

Report details show values from the authorized response, including server workforce totals and captured activity and material names and units. Protected reference fields and internal sections are omitted for clients. Associated photo cards reuse authenticated thumbnails and link to the existing preview and full-size viewer.

Internal users can open report history on demand. The timeline preserves server order and pagination and shows retained event labels, dates, actors, transitions and feedback. The main report stays available if history fails.

Approved report details and directory rows show the PDF control when the scoped report resource returns `pdf_download_available: true`. The Boolean combines PDF activation, runtime verification, and eligibility in the authorized report response. The protected download endpoint checks access again at export time. The binary adapter checks the media type and PDF signature, uses the server filename with a local fallback, and releases temporary object URLs. The download control performs no availability probe.

S5.22 fixes the reviewed workspace input and output issues with exclusive file creation, input digest verification by the worker, and PDF digest verification against the result returned over the child process pipe. Production qualification still requires the outstanding runtime, host filesystem, concurrency, recovery and typography checks. The activation defaults remain off.
# S5.19 client and dashboard integration

Assigned clients use the same directory, project previews and detail route. The client role takes precedence on mixed-role accounts. Client views use publishable report data and authorized associated photos, with internal attribution, workflow controls, hours, structured detail and history excluded.

The dashboard uses the existing scoped collection and server pagination. Workers is the stored per-report `total_workers_present` value. Preview rows do not supply publication visibility or company-wide workforce totals. Existing dashboard KPIs and project progress retain their established definitions.

Project previews use the nested report list. Dashboard and directory detail links carry their active search filters for the return path. Report workflow invalidation refreshes the scoped collection, project preview, detail, history and associated photos as applicable. PDF deployment gates remain in force.

S5.20 carries authenticated browser checks for assigned and mixed-role clients, filtered navigation, protected media, mutation refresh, loading and failure states, and responsive layouts.
