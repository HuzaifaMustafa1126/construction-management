# S5.23 company document templates | Final acceptance

**Decision at S5.23.8.3:** Implementation complete. Automated acceptance is scoped to the feature and known regression baseline. Local services and schema are ready. Authenticated browser QA and private workspace isolation remain pending. Production is unqualified.

Implementation checkpoint: `e81a02cc22ce669e019c609d38d6c24bc1633011` on `main`, directly after bbaeac6. The 24 modified and 14 added files are already committed. The working tree started clean and local `origin/main` was even (no fetch). This record supplements the [S5 acceptance report](S5_FINAL_ACCEPTANCE_REPORT.md) and [API contract](S5_FRONTEND_API_CONTRACT.md).

## Milestones

| Phase | Delivered or verified |
| --- | --- |
| S5.23.1 | Reviewed the protected report export, tenant boundary and client disclosure rules. The server owns the template registry, validation and rendering. |
| S5.23.2 | Added the company settings model and migration 51. One row per company and document type, restrictive company FK, nullable JSON overrides, schema version and independent revision. |
| S5.23.2.1 | Retain the previously accepted isolated MariaDB migration and constraints evidence. No persistent runner or contention test was repeated here. |
| S5.23.3 | Integrated effective settings, conditional writes, reset and audience projection with the existing renderer. |
| S5.23.4 | Premium Daily Site Report uses the shared Blade view, DOMPDF worker and page numbers. |
| S5.23.5 | Added authenticated, company-bound logo management and verified branding in the PDF snapshot. |
| S5.23.6 | Extended React Settings and Company Profile with the registry-driven editor, local sketch, revision-aware drafts and logo controls. |
| S5.23.7 | Added explicit server-rendered draft samples, separate audiences, open and download controls. |
| S5.23.8.1 | Verified the development writer and reader, applied schema and local PDF prerequisites. |
| S5.23.8.2 | Runtime preflight passed. Live browser verification stopped at the unavailable Windows automation connection. No session, company change or live download was accepted. |
| S5.23.8.3 | Reviewed contracts and repeated isolated regression and compatibility checks. No authenticated browser attempt. |

## Contracts and access

All paths below are relative to `/api/v1`. Company scope comes from the authenticated tenant. Settings and direct logo reads require an active same-company `company_admin` with `company.view`. Any client role excludes the account, even with administrator grants. Changes also require `company.update`. Read-only administrators may preview the effective saved settings. A different normalized candidate requires write access.

| Endpoint | Behavior |
| --- | --- |
| GET `/company/document-settings/daily_site_report` | Effective settings, defaults, options, required and optional sections, template and schema identifiers, revision and ETag. A default read creates no row. |
| PUT / DELETE at the same path | Replace the complete validated configuration or restore defaults with an empty body. Use one quoted current revision in `If-Match`. Missing, malformed and stale preconditions return 428, 400 and 412 respectively. |
| GET / POST / DELETE `/company/logo` | Authenticated PNG, multipart `logo` upload or replacement, and confirmed removal. A missing or invalid managed image falls back to company identity. |
| POST `/company/document-settings/daily_site_report/preview` | JSON only: `template_id`, `schema_version`, complete `settings`, and `audience` (`internal` or `client`). Private no-store PDF named `daily-site-report-{audience}-sample.pdf`. |
| GET `/projects/{id}/daily-reports/{reportId}/pdf` | Protected approved report download with saved settings. Directory and details use `pdf_download_available` and the authenticated binary adapter. |

The [registry](../backend/config/document_templates.php) fixes premium A4 portrait, DejaVu Sans and white background. It supports primary and accent colors, company information and managed logo visibility, heading and subtitle, number and date formats, header style, spacing, section headings, progress, one or two photo columns, captions, footer text, contacts and page numbering. Report identity, project information and work summary are mandatory. Optional sections can be hidden or reordered: conditions, progress, workforce, activities, materials, photos, issues and delays, safety, visitors, general notes and review.

The [settings service](../backend/app/Services/CompanyDocumentSettingsService.php) validates against server defaults and locks the company and settings during writes. Effective changes increment revision and log an audit event. No-op saves keep revision. A real reset preserves the row and advances the revision. Restore using the latest revision, retaining legitimate audit history. Stale drafts require explicit review. Missing schema returns 503 for management, with the previous report fallback preserved.

The [logo service](../backend/app/Services/CompanyLogo.php) accepts static PNG, JPEG or WebP up to 2 MiB and 2048 x 2048. It normalizes to private PNG, verifies the tenant-bound reference and digest, and preserves the previous asset on replacement failure. Logo operations do not change template revisions. The UI uses authenticated blobs and never treats legacy strings as URLs.

The [editor](../frontend/src/features/settings/pages/DocumentTemplatesPage.jsx) uses the existing Axios client and company/user-scoped TanStack Query keys. The sketch updates locally. [Actual samples](../frontend/src/features/settings/documents/PdfPreview.jsx) render on demand only. Changing the draft marks an existing PDF outdated and hides download until refreshed. Cancellation, request failure and retry preserve drafts. Changing audience or identity, closing and unmounting release sample URLs. Open and download remain alternatives to native embedding.

The [renderer](../backend/app/Services/DailySiteReportPdfRenderer.php) uses one approved Blade view, a supervised CLI worker, private workspace, filesystem lock, image/text/output budgets and final snapshot comparison. A changed snapshot discards the PDF (409). Preview uses synthetic data and bundled images with authorized company identity and optional managed logo. It creates no report, photo, saved override, revision or workflow event. The audience changes the disclosure projection without impersonating a user. Samples carry a preview-only header. Invalid settings return 422, a busy renderer may return 429 and an unavailable runtime returns 503.

Real downloads require active scope, `daily_reports.view`, project and report access, approval and runtime availability. Clients also need assignment and publication. Internal details follow existing permissions. Client output excludes hours, private activities, materials, internal issues, notes, review attribution, private contacts and customized internal header/footer copy. Approved published photos still require photo access. A permitted managed logo may appear. Layout cannot expand disclosure. Future downloads use current saved settings, including for older reports.

## Local evidence and regression

XAMPP development only: `construction_management` at 127.0.0.1:3306, MariaDB 10.4.32. All 51 repository names matched the migration ledger. No pending migration. Migration 51 is `2026_12_29_090000_create_company_document_settings_table.php`. The settings row has schema version 1, revision 1 and valid overrides. Four company logo columns are null. Baseline counts: 10 users, 13 role links, two projects, two clients, two tasks, five reports, three site photos and 109 activity entries. Inventory transactions and project inventories are empty. A second guarded read after the full suite matched the initial counts, logo-null count and revision. These aggregate checks do not establish byte-for-byte record identity.

Both local PDF flags resolved true. The configured worker is `C:\xampp\php\php.exe`. The availability check passed, GD supports JPEG/PNG/WebP and both bundled images decoded. Production defaults remain off. No development migrations, business writes, private asset edits or activation changes were performed. SQLite exercised migrations only in memory.

### Automated evidence

Isolation was checked before each PHP run: Laravel testing, SQLite `:memory:` with an empty main file path, SQLite activity logging, array cache and sessions, and temporary storage for private files, workspaces and compiled views. PHPUnit discovery covered Unit and Feature, excluding the standalone MariaDB runner. Worker and image tests used fixtures. The local MariaDB connection was guarded separately and read only. No browser simulation is counted as live QA.

PHPUnit 11.5.57 on PHP 8.2.12 ran 371 tests (6,483 assertions): 366 passed, five known failures, no errors or skips. The full suite remains red. The JUnit report contains 171 passing cases with 5,055 assertions across 15 relevant classes.

The separate focused run passed 171/171 tests with 5,055 assertions (no skips). Filter: `CompanyTest|DailySiteReport|SitePhoto`. The 15 classes cover 15 company cases, 70 report cases outside PDF, 31 PDF cases, and 55 site photo cases. The full suite already includes these cases, so do not add the two runs. The historical intermittent PDF text assertion did not recur in either run.

The [technical debt register](S5_BACKEND_FINAL_AUDIT.md) remains open. TECH-001 is department supervisor access, TECH-002 inventory reporting, TECH-003 project inventory and TECH-004 stock adjustment. Those scenarios returned 403 instead of 200 for the first three and 201 for the last. TECH-005 is the missing `admin.password` in the platform company fixture (422 instead of 201). No permissions, fixtures or unrelated modules were changed.

| Verification | Evidence |
| --- | --- |
| Document settings and identity | Company tests cover defaults, tenant boundaries, registry validation, audit, stale revisions, logo normalization, replacement and removal. React tests cover direct routes, read-only admins, mixed-role exclusion, navigation, file errors, save, confirmed reset, mandatory sections, immediate sketch, conflict recovery and scoped caches. |
| Worker and access | Existing report and photo tests cover approval, project and tenant scope, mixed-role client restrictions, derivative and original processing, authenticated downloads, branding, validation, internal/client samples, workspace cleanup and snapshot changes. |
| Frontend | 113 passed across 18 maintained files. Preview tests cover explicit draft submission, cancellation, invalid response, retry, outdated status, audience switching, sample download metadata and URL revocation. Report tests cover both PDF entry points and binary handling. Mocked transport does not qualify native browser behavior. |
| Quality | Targeted ESLint passed on 16 JS/JSX paths. Node used process-local temporary Web Storage. Vite built to temporary output with the existing chunk warning above 500 kB. Git whitespace and relative documentation file targets passed. |

## Open gates and manual checklist

**Security gate.** The inherited ACL on `backend\storage\app\private\daily-report-pdf` allows the Windows Users group to read and Authenticated Users to modify temporary files. Avoid sensitive rendering. Obtain explicit approval, record the ACL and worker identities, limit permissions on that directory to required service identities, SYSTEM and administrators, then verify isolation and cleanup with synthetic data. No ACL was changed.

**Browser QA pending.** Use existing approved accounts and an explicitly authorized development company. Obtain separate approval for reversible writes and report access. Use synthetic or approved nonsensitive branding until the workspace is secured.

1. Verify Company Admin navigation, effective values and revision. Check read-only controls, mixed-role denial and tenant switching.
2. Check company fallback, browse/drop, invalid files, proportions, upload, replacement failure, refresh and confirmed removal. Preserve the original logo.
3. Exercise mandatory sections, ordering and instant preview. Open and download both sample audiences, change a draft, check the stale warning, refresh and verify no persistence. Compare inline rendering with the downloaded bytes in a PDF-capable browser. Headless blank viewing remains unresolved.
4. With approval check save, refresh, revisit, exit warning, stale revisions and reset cancellation. Restore via current revision and verify the original effective settings.
5. Use an explicitly approved eligible report from the directory and details as admin and assigned client. Check saved branding, client exclusions, access denials, PDF readability and unchanged report data.
6. At 1440x900, 1280x800, 768x1024, 390x844 check focus order, keyboard operation, dialogs, errors, loading, overflow and action visibility. Table splits and final-page whitespace are optional refinements unless headings disappear or content clips or becomes unreadable.

**Production pending.** Qualify service-account isolation, private storage access, worker supervision, native memory, deployment-wide concurrency beyond the shared-filesystem lock, abnormal termination, orphan cleanup and recovery. Recheck dependency advisories and Arabic/Urdu RTL typography. Qualify the photo derivative worker and retain the documented original-file cleanup limitations. Leave production activation disabled pending separate approval.
