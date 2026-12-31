# S5 Frontend API Contract

See the [S5 final acceptance report](S5_FINAL_ACCEPTANCE_REPORT.md) for consolidated verification and the outstanding browser and deployment gates.

This contract describes the accepted implementation at `c47db7dffa09d266f593c390ca483cc5d6a0189a`. See the [backend audit](S5_BACKEND_FINAL_AUDIT.md) for the S5.9.3 regression results and activation gates. [Routes](../backend/routes/api.php), [validators](../backend/app/Http/Requests/Api/V1), [resources](../backend/app/Http/Resources/Api/V1) and the [permission catalog](../backend/app/Support/Authorization/PermissionCatalog.php) govern behavior.

## Transport and errors

Anyone holding the client role needs actual project assignment in the current company, including administrators with that role. Clients can read approved, published records and cannot manage either feature or read report history.

The S5.9.2 targeted SQLite regression passed 204 tests with 4,800 assertions, zero failures and zero skips.

Use the existing authenticated Axios client for the Sanctum, account-access and tenant-context middleware chain. Use the route project ID and the authenticated company context. Send JSON except for uploads, which use browser-generated multipart boundaries. Use date-only `YYYY-MM-DD` for inputs and keep them date-only in client state. Timestamps come from the server. Use decimal strings in form state and at submission where exact precision matters. IDs are positive integers and visibility flags are Booleans.

JSON reads wrap records in `data`. Mutations generally return `{data,message}`, and deletes return `{message}`. Pagination varies by endpoint as documented below. Validation returns 422 with `{message,errors}`, where error values are arrays and nested rows use dot-index paths. Preserve draft form input when mapping these errors. Unauthenticated requests can return 401, missing permissions or policy failures 403, and missing, foreign-tenant or concealed project/record paths 404. Error precedence can vary with the route and validator. Mutation buttons are advisory and server authorization and locking still apply.

## Daily Site Reports endpoint inventory

In these tables `R` expands to `/api/v1/projects/{id}/daily-reports` and `D` to `/api/v1/projects/{id}/daily-reports/{reportId}`. `A` means the `company_admin` role in the current company. An internal project user is an assigned non-client, or an administrator where the policy grants company-wide access.

| Method and route | Access and state | Input | Success and specific errors |
| --- | --- | --- | --- |
| GET `/api/v1/daily-reports` | `daily_reports.view`, accessible projects. Client query limits to approved and visible. | Optional title `search` up to 255, `status`, positive `project_id`, `date_from`, `date_to`, `page`, `per_page`. | 200 compact rows, default 4, sorted by report date then ID descending. Inaccessible project filter returns 404. |
| GET `R` | `daily_reports.view`, accessible project. Client query limits to approved and visible. | Optional title `search` up to 255, exact `date`, `date_from`, `date_to`, `status`, `sort=report_date\|created_at`, `direction=asc\|desc`, `page`, `per_page`. | 200 report list rows, default 15, report date descending. |
| POST `R` | `daily_reports.create`, project access, non-client. | General and structured fields below. | 201 detail and message. Creates draft, visibility off. Duplicate live date in project returns 422 `report_date`. |
| GET `D` | `daily_reports.view` and report view policy. | No body or filters. | 200 detail. Hidden detail returns 404. |
| PATCH or PUT `D` | `site_reports.update`, creator or A, draft or changes required. | Partial JSON using the rules below. | 200 detail and message. Forbidden edit 403, duplicate date or invalid input 422. |
| POST `D/submit` | `site_reports.update`, creator or A, draft or changes required. | Empty body or empty object. | 200 detail and message, enters submitted and replaces submission attribution. Clears review metadata and client visibility. Invalid transition 422 `status`. Incomplete saved data 422 with field errors and `errors.report` for missing title/completed work. |
| POST `D/review` | `daily_reports.approve`, non-client with project access, different from creator, submitted. A required for true `publish_to_clients`. | Required `action=approve\|request_changes`. `review_notes` nullable string up to 5,000 and required for changes. Optional Boolean `publish_to_clients` for approval only. Defaults false. | 200 detail and message, enters approved or changes required. Unauthorized publication 403, invalid transition 422 `status`. |
| PATCH `D/visibility` | `daily_reports.approve` plus A. True only for approved. | Required Boolean `is_client_visible`. | 200 detail and message. Invalid publication 422 `is_client_visible`. Backend accepts false in any state. |
| GET `D/history` | `daily_reports.view`, non-client, accessible report, any state. | Optional page settings, default 20. | 200 `{data,links,meta}`. Client or missing permission 403. |
| DELETE `D` | `site_reports.delete` plus A, any state. | No body. | 200 message. Soft delete preserves child data. A deleted report no longer reserves its project date. |
| GET `D/photos` | `daily_reports.view` and parent view policy plus `photos.view`. | No filters or pagination. | 200 `{data:[photo,…]}`, photo date descending. Parent access or report grant failure is concealed as 404; missing photo grant returns 403. Approved and published children only for clients. |
| GET `D/pdf` | `daily_reports.view`, approved, PDF runtime gates. Internal may export unpublished. Clients, including mixed-role actors, also need actual assignment and publication. | No body, filters or format parameter. | 200 PDF attachment, with dedicated errors below. |

Both report collections have optional page integers at least 1 and `per_page` 1–100. Cross-project date bounds are ISO dates and ordered when both are supplied. Project-specific validators use Laravel date rules and require `date_to` to be on or after `date_from` when applying the upper bound. Send a lower bound with an upper bound in project-specific filters. List status values are `draft`, `submitted`, `changes_required`, `approved`.

The compact rows contain `id`, `project:{id,name,code}`, `title`, `report_date`, nullable `creator:{id,name}`, `summary` (completed work or work in progress, limited to 280 with Laravel truncation), `total_workers_present`, and `status`. Cross-project `meta` includes `current_page,last_page,per_page,total,from,to`. Project collection `meta` includes the first four. Its rows use the report resource without internal detail sections. Client project rows also include temperature, and client compact rows omit creator.

History is newest first and exposes `id,event,label,actor,created_at`, with nullable actor `{id,name}`. Allowed events use the `site_report.` prefix and suffixes `created,updated,submitted,changes_requested,approved,visibility_changed`. Depending on the event, rows include `previous_status,new_status,review_notes,previous_visibility,new_visibility`. Resubmission uses the submitted event with label “Resubmitted”. Render event labels and review notes as plain text.

### Report write and detail fields

| Field | Create and PATCH/PUT validation | Detail |
| --- | --- | --- |
| Project | Take from route. | `project:{id,name,code}`. |
| `report_date` | Required on create, valid date, unique among live reports in project. | Date string. |
| `title` | Required on create, string up to 255. | String. |
| `work_completed` | Required on create, string up to 10,000. | String. |
| `work_in_progress` | Optional nullable string up to 10,000. | String or null. |
| `issues`, `delays`, `general_notes` | Optional nullable strings up to 10,000 each. | Internal string or null. |
| `delay_reason`, `safety_notes`, `visitor_notes` | Optional nullable strings up to 5,000 each. | Internal string or null. Safety and visitor fields are detail only. |
| `weather_conditions` | Optional nullable string up to 255. | String or null. |
| `temperature` | Optional nullable number −80 to 65, at most one decimal place. | Decimal string or null. |
| `progress_percentage` | Optional nullable integer 0–100. | Integer or null. |
| `workers` | Required key on create, array up to 50, can be empty. | Rows and totals below. |
| `activities`, `materials` | Optional lists, up to 100 each. | Rows below where eligible. |

On update, omitted scalar fields stay unchanged, and explicit null clears a nullable field. `report_date`, `title`, and `work_completed` remain required when supplied. Do not echo `company_id,project_id,total_workers_present,status,man_hours,total_man_hours,is_client_visible,created_by,submitted_by,submitted_at,reviewed_by,reviewed_at,review_notes` or calculated worker fields into content requests. Detail also includes `id,status,is_client_visible,created_at,updated_at`. Internal detail adds `creator,submitted_by,submitted_at,reviewed_by,reviewed_at,review_notes`. IDs and timestamps for an event may be null until it happens.

**Workforce.** Each row needs a distinct `worker_type` from `mason,helper,electrician,plumber,carpenter,painter,steel_fixer,operator,other` and integer `workers_present >= 0`. Optional nullable `hours` is the average per worker, 0–24 with up to two decimals. Internal detail includes decimal string or null `hours` and calculated `man_hours` for each trade, integer `total_workers_present`, and decimal string or null `total_man_hours`. Man-hours multiply count by known average hours. One positive-count trade with missing hours makes the total unknown. Unknown hours on zero-count rows do not make otherwise known totals unknown. With no known rows the total is null. Omitting `workers` leaves rows unchanged. Sending it replaces the set by trade. A retained trade with omitted hours preserves its hours, explicit null clears them, and a new trade without hours starts with null.

**Activities.** Every entry has `description` up to 2,000. A distinct positive `id` may identify an existing row of this report on update only. Optional positive nullable `phase_id` and `task_id` use accessible same-project references for new or changed bindings. A new or changed task with omitted phase resolves its current phase; an inconsistent supplied phase is rejected. `quantity` and `unit` are nullable and required together when populated. Quantity is 0–999999999.999, at most three decimals, and unit is a string up to 50. Optional nullable `progress_percentage` is 0–100 with up to two decimals. Detail includes ID, description, quantity (decimal string), unit, progress (decimal string), and permitted `phase_id,task_id,phase_name_snapshot,task_title_snapshot`. Snapshots can outlive the reference. Fields can be omitted due to permissions. Rows return in ID order.

Omit the whole `activities` field when untouched. A supplied list replaces the collection, retaining rows by ID and creating entries without an ID. Absent existing IDs are removed, subject to protection for restricted references. A retained row with an omitted phase/task reference keeps its existing binding and snapshot, subject to task re-resolution when intentionally changed. Explicit null clears a reference, including its snapshot. Missing optional quantity, unit and progress on a retained row clear them. Preserve untouched historical references by omitting the reference keys, render the snapshot when returned, and avoid offering unavailable IDs as fresh choices. Keep restricted rows and do not let a failed picker lookup clear them.

**Materials.** Each entry has distinct positive `material_id` (integer or digit string), required `quantity` 0.001–99999999999.999 with up to three decimals, and optional nullable `notes` up to 255. Detail returns `material_id,material_name_snapshot,quantity,unit_snapshot,notes`. The name and unit snapshots are generated by the backend, with limits of 255 and 50. New selections need an active material in the company and an active available company or global unit. A linked category must belong to the company, including historical soft-deleted categories. Report material access requires an internal user with `materials.view`. An unauthorized supplied collection can return 403 even when empty. Omission preserves the set. A supplied list replaces it by material ID, keeping the stored name and unit for retained historical entries. Missing notes in a retained row clear them. A used historical item can remain editable as a report row even when unavailable for a new selection. Report material usage does not create inventory transactions.

For all three collections, `[]` means remove rows and `null` is invalid. Treat missing response fields as unavailable and omit their corresponding request sections. A partial scalar edit should send only changed fields. Build collection payloads from the full set of retained plus new rows only when editing that collection.

Example create body for `POST R`, followed by examples of approval and a narrowly scoped content update.

```json
{
  "report_date": "2026-12-22",
  "title": "Foundation work",
  "temperature": "22.5",
  "work_completed": "Completed south footing formwork.",
  "workers": [{"worker_type": "carpenter", "workers_present": 3, "hours": "7.50"}],
  "activities": [{"description": "Set footing forms", "quantity": "12.000", "unit": "m"}],
  "materials": [{"material_id": 41, "quantity": "12.000", "notes": "South footing"}]
}
```

- `POST D/review` with `{"action":"approve"}` approves for internal use. `{"action":"request_changes","review_notes":"Clarify the footing location."}` sends the report back.
- `PATCH D` with `{"weather_conditions":"Clear","temperature":null}` edits only those two scalar fields.
- Example 422 duplicate date envelope is `{"message":"…","errors":{"report_date":["…"]}}`. Use the returned message instead of relying on literal text.

A compact collection response for `GET /api/v1/daily-reports?project_id=4` looks like this.

```json
{
  "data": [
    {
      "id": 81,
      "project": {"id": 4, "name": "South site", "code": "SOUTH"},
      "title": "Foundation work",
      "report_date": "2026-12-22",
      "creator": {"id": 9, "name": "Site Lead"},
      "summary": "Completed south footing formwork.",
      "total_workers_present": 3,
      "status": "draft"
    }
  ],
  "meta": {"current_page": 1, "last_page": 1, "per_page": 4, "total": 1, "from": 1, "to": 1}
}
```

### Report workflow matrix

| State | View | Edit | Submit / resubmit | Request changes / approve | Publish / unpublish | Delete | History | PDF |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| `draft` | Internal V | E | E submit | — | A+R false only | A+D | Internal V | — |
| `submitted` | Internal V | — | — | R, non-client, noncreator | A+R false only | A+D | Internal V | — |
| `changes_required` | Internal V | E | E resubmit | — | A+R false only | A+D | Internal V | — |
| `approved`, unpublished | Internal V | — | — | — | A+R publish or set false | A+D | Internal V | Internal V with runtime gates |
| `approved`, published | Internal V, assigned client V | — | — | — | A+R unpublish or set true | A+D | Internal V | Internal V or assigned client V with runtime gates |

V is `daily_reports.view`, E is `site_reports.update` plus creator or A, R is `daily_reports.approve`, and D in this matrix is `site_reports.delete`. The client role takes precedence over all other roles for these features. Show combined approval/publication only to an eligible reviewer with A and R. Initialize and reset publication off, and omit `publish_to_clients` for users without publication authority or when requesting changes.

## Site Photos endpoint inventory

`P` expands to `/api/v1/projects/{id}/photos` and `F` to `/api/v1/projects/{id}/photos/{photoId}`. Time categories are `morning,afternoon,evening` and approval states are `pending,rejected,approved`.

| Method and route | Access and state | Input | Success and specific errors |
| --- | --- | --- | --- |
| GET `/api/v1/site-photos` | `photos.view`, accessible projects, client approved and published only. | Optional `project_id` positive integer, `date_from,date_to` ISO ordered dates, `page,per_page`. | 200 compact gallery and meta. Default 3, photo date then ID descending. Inaccessible project filter returns 404. |
| GET `P` | `photos.view`, accessible project, client approved and published only. | `search` caption up to 255, `date,date_from,date_to` valid dates and ordered range, `time_category,approval_status`, `sort=photo_date\|created_at`, `direction=asc\|desc`, `page,per_page`, all optional. Client status filter is ignored. | 200 full photo rows and meta, default 15, photo date descending. |
| POST `P` | `photos.create`, non-client with project access. | Multipart `photo` and shared metadata below. | 201 photo and message. Starts pending and unpublished. |
| POST `P/batch` | Same as single upload. | Multipart `photos[]` array of 1–10 files and one set of shared metadata. | 201 array of photos and message. One transaction for all rows and audit entries, with storage cleanup on failure. |
| GET `F` | `photos.view` and photo view policy. Any internal state, approved and published for clients. | No body. | 200 photo, concealed record 404. |
| PATCH or PUT `F` | `photos.update`, non-client with project access. A any state, uploader pending or rejected. | Partial metadata only. Report association is a metadata field. | 200 photo and message. Original stays intact. |
| POST `F/review` | `photos.approve` plus A, pending. | `action=approve\|reject`, optional nullable `review_notes` up to 5,000, required on reject. | 200 photo and message. Review always makes visibility false. Wrong state 422 `approval_status`. |
| POST `F/resubmit` | `photos.update`, non-client, project access, uploader or A, rejected. | No body or JSON `{}`. | 200 photo and message, becomes pending, clears reviewer/time/notes and visibility. Nonempty payload, valid JSON list/scalar or files yield 422 `payload`, wrong state yields 422 `approval_status`. |
| PATCH `F/visibility` | `photos.approve` plus A. True only when approved. | Required Boolean `is_client_visible`. | 200 photo and message, invalid publication 422 `is_client_visible`. False accepted in any state. |
| DELETE `F` | `photos.delete` plus A, any state. | No body. | 200 message. Soft delete retains files. |
| GET `F/file` | `photos.view` and photo view policy. | No body. | 200 original bytes or 404 for concealed/missing original, including missing view grant. |
| GET `F/file/thumbnail`, GET `F/file/preview` | Same as original. | Fixed path variant. | 200 derivative WebP or original fallback, with `X-Site-Photo-Variant: thumbnail\|preview\|original`. No usable derivative or original returns 404. Unsupported route variants return 404. |

Both photo galleries use `page >= 1` and `per_page` 1–100. Compact rows contain `id,project:{id,name,code},caption,photo_date,time_category`, without photo workflow fields. Cross-project `meta` is `current_page,last_page,per_page,total,from,to`. Project gallery `meta` is `current_page,last_page,per_page,total`.

Shared metadata includes required valid `photo_date` and allowed `time_category`, optional nullable `caption` up to 255, `description` up to 5,000, and nullable integer `daily_site_report_id` for a live report in the same tenant and project. On edit all metadata keys are optional, and the first two remain required when supplied. Omit the report ID to keep it and send null to unlink. Only JPEG, PNG and WebP images up to 10,240 KiB each are accepted. Deployment body and multipart limits can reject large requests before application validation. Side effects on failure are described in the audit. Server fields including company/project, uploader, approval, visibility, reviewer, filenames, storage paths, MIME and size are protected on metadata writes. File replacement is prohibited via metadata update.

Full photo rows contain `id,project_id,daily_site_report_id,caption,description,photo_date,time_category,uploader,file_size,mime_type,created_at,updated_at`. The uploader shape is `{id,name}` when loaded. Internal rows add `approval_status,is_client_visible,reviewed_by,reviewed_at,review_notes`. Association, caption, description and review fields can be null. File size is in bytes. No storage or derivative record internals are exposed.

Example upload parts are `photo=<file>`, `photo_date=2026-12-22`, `time_category=morning`, `caption=South footing` and optional `daily_site_report_id=81`. For batch, append each file under `photos[]`. A 201 JSON response contains `data` as a full photo object for single or an array of those objects for batch. Example metadata update is `{"caption":"South footing after correction","daily_site_report_id":null}`. Example review is `{"action":"reject","review_notes":"Identify the footing in the caption."}`. Example 422 for batch validation can include `errors["photos.0"]`. Bind metadata errors and file errors separately and keep file selection on actionable validation failures.

### Photo workflow matrix

| State | View / file | Edit metadata | Review | Resubmit | Publication | Delete |
| --- | --- | --- | --- | --- | --- | --- |
| `pending` | Internal with `photos.view` | Uploader or A with `photos.update` | A with `photos.approve` | — | A with `photos.approve`, false only | A with `photos.delete` |
| `rejected` | Internal with `photos.view` | Uploader or A with `photos.update` | — | Uploader or A with `photos.update` | A with `photos.approve`, false only | A with `photos.delete` |
| `approved` | Internal with `photos.view`, assigned client with grant when published | A with `photos.update` | — | — | A with `photos.approve`, true or false | A with `photos.delete` |

Show rejection notes to eligible internal users, enable correction using the metadata form, and require a deliberate second action to resubmit. Keep the previous rejection visible until the resubmit request succeeds. After success invalidate detail, gallery and associated photo queries. Never send metadata or image bytes in the resubmit call. The original remains intact and prior rejection remains in backend audit evidence. There is no photo history API in this route inventory.

### Protected image delivery

Request gallery cards and report-associated thumbnails with `/file/thumbnail` (up to 400 px), detail dialogs with `/file/preview` (up to 1,600 px), and explicit original/full-resolution viewing with `/file`. Variants prefer a usable ready WebP for the current processor version. Pending, failed, missing or stale derivatives, legacy records, and unavailable derivative schema can fall back to the authorized original on the same request. This works with derivative generation disabled. Avoid background polling based on a fallback response. The regular original endpoint does not send the variant header.

Binary delivery uses private no-store, inline disposition, content type, content length and nosniff. Extend the existing protected blob hook to include variant, tenant, actor, project and photo in fetch identity as applicable. Abort obsolete requests, revoke object URLs after replacement/unmount, and load visible media on demand. Loading, unavailable/unauthorized and retryable errors should have a placeholder with stable dimensions. Do not pass protected routes directly as unauthenticated image URLs or persist image bytes in durable caches.

## PDF export

`GET /api/v1/projects/{id}/daily-reports/{reportId}/pdf` serves `application/pdf` with attachment filename `daily-site-report-{reportId}-{YYYY-MM-DD}.pdf`, content length, private no-store and nosniff. `photos.view` controls inclusion of eligible images and is optional for the PDF itself. Materials and reference data also respect their access rules. Delivery rechecks authorization and the applicable snapshot before returning bytes.

Use the authenticated Axios blob path, abort obsolete requests, suppress double-clicks, validate response MIME, create a temporary object URL and revoke it after download. Parse JSON error blobs when present. Handle 401 as expired authentication, 403 as forbidden, 404 as missing or concealed, 409 as refresh then retry, 422 as report/export limits, 429 as rate or concurrent-export limit with `Retry-After` where provided, 503 as unavailable or timed out, and 500 as an unexpected export failure. There is no public PDF capability endpoint. Keep the action hidden or disabled behind approved deployment configuration, without probing for availability. Default server flags `DAILY_REPORT_PDF_ENABLED` and `DAILY_REPORT_PDF_RUNTIME_VERIFIED` are both false. The configured rate is five requests per minute per tenant and actor, with a separate nonblocking renderer lock for the shared private root.

Default bounds include 20 eligible photos, 10 MiB per original, source edge 8,192 and 16 million source pixels, embedded edge 1,600, up to 20 million total normalized pixels and 12 MiB normalized image bytes, 1.5 MiB text, 20 MiB output, 64 MiB sampled workspace, 256 MiB PHP memory budget and 30-second render deadline. These are server limits, not guarantees about production resource use.

## Permission and field visibility

Use current company-scoped effective grants and role checks from the auth provider, then apply ownership, assignment, state and capability gates. `site_reports.view`, `site_reports.create` and `site_reports.approve` are aliases for `daily_reports.view`, `daily_reports.create` and `daily_reports.approve`. `site_reports.update` and `site_reports.delete` retain those identifiers. The catalog entries `site_photos.view`, `site_photos.upload` and `site_photos.delete` are separate from the `photos.*` route grants and are not aliases.

| Capability | Effective gate |
| --- | --- |
| Report directory and detail | `daily_reports.view` plus scope and visibility |
| Create report | `daily_reports.create` and non-client project access |
| Edit / submit | `site_reports.update` and creator or A, eligible report state |
| Review | `daily_reports.approve` with project access, non-client, noncreator, submitted |
| Publish report | `daily_reports.approve` plus A and eligible state |
| Report history | `daily_reports.view`, report access, non-client |
| Workforce hours, safety and visitor notes | Internal detail, normal create/update grants for writes |
| Structured activities | Internal detail, ordinary report write grants. Phase/task reads and bindings additionally use the corresponding project policies and grants, `projects.view` for phases and `tasks.view` for tasks. |
| Materials | Internal plus `materials.view` and report access, with ordinary report grants for writes |
| Photo gallery / image use | `photos.view`, project access and client publication gate |
| Photo upload | `photos.create` plus non-client project access |
| Photo review and publication | `photos.approve` plus A and eligible state |
| Photo resubmission | `photos.update` plus non-client project access, uploader or A, rejected |
| PDF export | `daily_reports.view`, approved and authorized report and both runtime flags. Client actual assignment and publication also required. |

| Projection | Internal | Client |
| --- | --- | --- |
| Report directory | Compact summary and status. | Creator omitted. Assigned projects and approved, published reports only. |
| Project report list | Report base fields, counts and reviewer metadata. | Public fields, temperature and workforce counts. Internal notes and attribution omitted. |
| Report detail | Internal hours and notes, activities with authorized references, materials with permission, review metadata. | Temperature remains visible. Issues, delay details, general, safety and visitor notes, hours, activities, materials and creator, submission and review attribution are omitted. |
| History | Scoped, sanitized events. | Denied. |
| Cross-project photo gallery | Compact preview shape. | Same compact shape, approved and published only. |
| Project photo, detail and association row | Base metadata plus approval, visibility and review fields. | Base metadata including uploader, report association, MIME and size. Approval, visibility and review fields omitted. |
| PDF | Internal details where permitted. | Reduced report narrative and attribution, no structured internal sections, approved and published photos only when photo access permits. |

## Existing React compatibility

The workspace already routes `/daily-reports`, `/daily-reports/new`, `/daily-reports/:id`, `/daily-reports/:id/edit`, `/site-photos`, `/site-photos/upload` and `/site-photos/:id`. The route guards and navigation expose feature permissions and auth context. Per-record controls still require effective grant, status, association and ownership checks. [Route tree](../frontend/src/routes/AppRoutes.jsx), [navigation](../frontend/src/components/layout/navigation.js).

| Classification | Existing surface | S5 integration |
| --- | --- | --- |
| Already compatible | Daily report directory, cross-project adapter and TanStack filtering, list pagination, report detail base fields, standard submit and delete calls, associated photo query. | Keep existing envelopes and project ID handoff. Preserve status filtering and company/user query isolation. |
| Requires extension | DailyReportForm, section components, Zod schema, create/edit pages, worker field. | Add workforce hours, structured activities/materials, temperature, safety and visitor notes. Keep the serializer aware of omitted references and untouched collections. Add field-level validation and read-only snapshot displays. |
| Requires correction | DailyReportDetailsPage review modal and approval action. | Start publication off each time, enforce capability-gated rendering and payload construction, and keep standalone publication. |
| Missing | Report history drawer or panel and PDF download action/adapter. | Add scoped history pagination and use existing dialogs/panels. Gate PDF action with approved availability configuration. |
| Already compatible | Site photo uploader, metadata form, project gallery, detail review/visibility, report association and original-byte adapter. | Preserve multipart progress, upload mode, project linkage and error handling. |
| Requires extension | Cross-project photo adapter and collection query exist. The gallery page uses a project-selected path. | Connect the compact cross-project view where required. Use nested `project.id` to build detail/blob requests, and expose only filters its endpoint supports. |
| Requires extension | SitePhotoCard, SitePhotoGallery, ProtectedPhoto and useProtectedPhoto. | Add variant-aware fetching and reuse authenticated blob lifecycle, placeholders and cancellation. |
| Missing | Explicit rejected-photo resubmission adapter and control. | Reuse metadata editing, then add empty-body resubmission with policy-aware button and invalidation. |
| Reusable shared component | Auth permission helpers, Axios client, TanStack Query keys/hooks, form field wrappers, alerts, buttons, modal/drawer patterns, date inputs, file uploader and status badges. | Follow existing design system and feature hierarchy. Extend existing components where their behavior fits. |

React source anchors are the [Daily Reports feature](../frontend/src/features/daily-reports), [Site Photos feature](../frontend/src/features/site-photos), [frontend architecture](../frontend/FRONTEND_ARCHITECTURE.md), and [design system](../frontend/DESIGN_SYSTEM.md).

## Recommended sequence

1. Use the S5.9.3 acceptance results and the current React architecture as the frontend integration baseline. Extend the existing screens and retain the dashboard's compact report and photo queries, project navigation and permission gates.
2. Extend adapters, query keys and serializers, then integrate report aggregate forms and detail fields. Verify retained historical references, missing-versus-null fields and decimal handling.
3. Integrate the report workflow controls and history, with gated and opt-in publication. Exercise internal reviewer, administrator and client views.
4. Integrate the cross-project photo gallery, protected variants and rejected-photo correction and resubmission. Verify original fallback and stale-request cleanup.
5. The directory and details use `pdf_download_available` and the authenticated binary adapter. Keep production PDF activation disabled until [deployment qualification](S5_23_DOCUMENT_TEMPLATES_FINAL_ACCEPTANCE.md) is complete.

## Company document settings

Use `GET /api/v1/company/document-settings/daily_site_report` to load the
editor. `PUT` replaces the complete presentation configuration, and
`DELETE` restores defaults. Both writes use the same URL. Read access
requires an active same-company administrator with `company.view`. Writes
also require `company.update`. A client role excludes the account even when
it also has the administrator role. Company ownership comes from the tenant
context.

Each success returns HTTP 200 with a private, no-store response and a quoted
revision ETag. For example, a first GET returns `ETag: "0"` and a `data`
object containing:

- `document_type: "daily_site_report"`, `template_id: "daily_site_report_premium"`,
  `schema_version: 1` and `revision: 0`.
- `settings`, `defaults` and `options`. The first two are complete objects
  with `branding`, `header`, `footer`, `formatting`, `photographs` and
  `sections`. `options` lists server-supported enum choices by dotted path.
- `optional_sections` and `mandatory_sections` with section IDs, plus
  `using_defaults` and `stored_settings_valid`.

An example response excerpt for the first GET is shown below. The full
response also includes the configuration objects and section lists above.

```json
{
  "data": {
    "document_type": "daily_site_report",
    "template_id": "daily_site_report_premium",
    "schema_version": 1,
    "revision": 0,
    "using_defaults": true,
    "stored_settings_valid": true
  }
}
```

A PUT body can be built directly from the GET response. For example:

```js
const { template_id, schema_version, settings, revision } = response.data;
const headers = { "If-Match": `"${revision}"` };
const body = {
  template_id,
  schema_version,
  settings: {
    ...settings,
    photographs: { ...settings.photographs, columns: 1 },
  },
};
```

Send the complete body with PUT and an empty body with DELETE. Each write
requires one strong quoted revision such as `If-Match: "0"`. Missing headers
return 428. Malformed headers, weak tags, lists and wildcards return 400.
A stale revision returns 412. Reload before retrying. Validation returns 422
with Laravel's field-keyed `errors` (for example `settings.sections.0.id`).
Unknown fields, unsupported document types, missing settings, unsupported enum
values and repeated or unknown section IDs are rejected. Preserve nullable
fields, booleans and integers from the response when submitting.

Defaults include navy `#18344A`, accent `#C2410C`, white background, an A4
portrait layout, DejaVu Sans, comfortable spacing, two photo columns and
visible captions. Heading defaults to Daily Site Report, subtitle and footer
text to null, logo and footer contacts to off, and numbering to page of total.
The response is authoritative for the complete defaults and preset choices.
Primary and accent colors accept six-digit hex values. Heading, subtitle and
footer limits are 80, 120 and 160 characters respectively, with plain text
only. Optional sections are an ordered list of unique `{ id, visible }`
entries covering every optional ID. Report identity, project information and
work summary are mandatory.

A default read creates no row. Identical saves and resets of untouched
defaults keep the current revision. An actual reset advances the revision and
preserves the row. If the database lacks migration
`2026_12_29_090000_create_company_document_settings_table.php`, settings
management returns 503 and existing PDF downloads use the previous defaults.

The premium A4 template renders optional sections in the configured order.
The mandatory work summary follows conditions and progress in the default
order and comes first among the content sections for a custom order.
The renderer applies colors, heading, subtitle, footer, company information,
contacts, date and number styles, spacing, header and section presets,
progress style, photo columns, caption visibility and page numbering.
Company identity remains visible as the branding fallback. Client files use
server-owned heading and footer text and their existing restricted projection.
The settings registry supports managed logos.
### Daily Site Report sample PDF

POST JSON to `/api/v1/company/document-settings/daily_site_report/preview` with
only `template_id`, `schema_version`, complete `settings` and `audience`
(`internal` or `client`). Active company administrators require company.view.
Client roles are excluded. Changes from the effective saved configuration
require company.update. The response is a private, non-cacheable PDF attachment
from synthetic data with authorized branding. Client projection excludes
internal content. No settings or revisions are written. Request a blob only
on explicit action, label stale results and release object URLs. Handle 403,
409, 422, 429 and 503, including missing schema or unverified runtime.

## Company logo (S5.23.5)

Use Settings > Company Profile > Company Logo as the single asset editor.
Use authenticated requests to `/api/v1/company/logo`. All three methods derive
the company from the current session. Omit company IDs, IDs, URLs and paths.
The active company administrator must have `company.view` for access and
`company.update` for changes. Any client role excludes the account.

| Method | Input | Success |
| --- | --- | --- |
| GET | No body. Request a blob with the authenticated API client. | 200 inline PNG with private, no-store caching and nosniff. A missing, legacy, unreadable or corrupt logo returns 404. |
| POST | Multipart form data with a single file named `logo`. Let the browser set the multipart boundary. | 200 JSON for either a first upload or replacement. |
| DELETE | No body. | 200 JSON. Repeated removal is safe and leaves legacy values inert. |

Example POST response:

```json
{"data":{"has_logo":true,"logo":{"id":"2b0312763cded39ae9ec440ac1b4a832","width":512,"height":128,"mime_type":"image/png"}}}
```

DELETE returns `{"data":{"has_logo":false,"logo":null}}`. The ID is opaque and
can identify a new version in the local cache. Always use the authenticated
GET operation for the current bytes. A company profile response retains its
nullable legacy `logo` field. Managed references serialize as null. Never assign
a legacy string to an image source or send a reference in a profile edit.

Accept a static PNG, JPEG or WebP with at most 2,097,152 bytes, 2,048 pixels
per side and 4,194,304 pixels total. The server validates the content, applies
JPEG orientation when EXIF is available and re-encodes to a private PNG up to
512 pixels on its longest edge. Handle 401 for authentication, 403 for
eligibility, 422 for validation (including `errors.logo`), 413 for upstream
body limits and 503 for unavailable storage or processing. Keep the previous
image on a failed replacement. Re-fetch the current image after an ambiguous
network error.

Show a local preview for a selected file, release old object URLs on changes
and unmount, disable duplicate actions while pending, confirm removal and
invalidate the tenant-specific image cache after success. Clear the image on
tenant change or sign-out. Display the company name when no usable logo exists.

The PDF Templates editor should reuse this image and save the boolean
`settings.header.show_logo` with the existing full, revision-checked settings
PUT. The default is false. Upload and removal leave the template revision
alone. When enabled, an assigned client can see the mark on an approved,
published report they can already download. Direct asset access and settings
remain restricted. Keep the existing 409 refresh handling on PDF downloads.
