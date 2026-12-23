# API Integration

## Verified source and client

These contracts were verified against the Laravel 12 project at `../backend` on 2026-10-27. Sources include `routes/api.php`, API controllers, Form Requests, `UserResource`, models, middleware, policies, `PermissionCatalog`, and `CompanyRoleInitializer`. The backend is authoritative.

`src/api/axiosClient.js` is the sole Axios client. It uses `VITE_API_BASE_URL` (normally `http://127.0.0.1:8000/api/v1`), sends JSON, attaches the session bearer token, and normalizes API failures. `src/api/endpoints.js` contains the currently shared endpoint adapters. All paths below are relative to `/api/v1`. Protected routes require Sanctum, an active user, a valid company assignment, and an operational company. Company routes also establish tenant scope. Validation failures use `{ message, errors: Record<string,string[]> }`; nested registration keys are dot paths such as `company.email`.

## Platform company creation and email verification

Anonymous company registration is retired. `POST /register-company` returns 404. Platform company creation is documented in `../docs/PLATFORM_COMPANY_MANAGEMENT.md` and is protected by Sanctum plus `platform.admin`.

### Retired: `POST /register-company`

The route is intentionally absent and returns 404 without writing data. Company creation moved to authenticated `POST /platform/companies`.

### `POST /administrator/password/setup` (public; 5/minute)

Accepts `{ email, token, password, password_confirmation }`. Passwords require at least 12 characters with mixed case, a number, and a symbol. Success returns `{ message }`. Invalid, expired, unknown, or previously used tokens return the same 422 message. The endpoint consumes Laravel's configured password-broker token and never changes company status.

### Platform company APIs

All `/platform/*` endpoints require Sanctum and `platform.admin`. `PATCH /platform/companies/{company}` accepts only `name`, `email`, `phone`, and `address`. The frontend edit route is `/platform/companies/:id/edit` and invalidates company list, detail, and dashboard query caches after a successful save.

```json
{
  "company": { "name": "Acme", "email": "office@example.com", "phone": "+92 300 1234567", "address": "Optional" },
  "admin": { "first_name": "Ayesha", "last_name": "Khan", "email": "ayesha@example.com", "phone": "+92 300 7654321", "password": "StrongPassword1!", "password_confirmation": "StrongPassword1!" }
}
```

Both objects are required. Company: `name` required string max 255; `email` required email max 255, globally unique; `phone` required string max 30 matching `^\+?[0-9][0-9\- ]{6,28}$`; `address` nullable string max 2000. Admin: names required strings max 100; `email` required email max 255, globally unique; `phone` nullable with the same phone rule; `password` required/confirmed, minimum 12 with mixed case, number, and symbol. Emails are trimmed/lowercased. Server-owned IDs, tenant, role/permission/status, verification, subscription, and audit fields are prohibited.

Created values: company `status=pending_verification`, `onboarding_status=pending_verification`, `subscription_status=trial`, `currency=PKR`, `timezone=Asia/Karachi`, `email_verification_required=true`; administrator `status=Active`, role `company_admin`.

HTTP 201 response:

```json
{
  "message": "Company registered successfully. Please verify your email.",
  "data": {
    "company": { "id": 1, "name": "Acme", "status": "pending_verification" },
    "admin": { "id": 1, "first_name": "Ayesha", "last_name": "Khan", "email": "ayesha@example.com", "email_verified": false },
    "onboarding_status": "pending_verification"
  }
}
```

Duplicate database values return 422 with `errors.registration`.

### `GET /verify-email/{id}/{hash}?expires=...&signature=...` (public signed link; 10/minute/IP)

The complete signed path/query must be preserved. Invalid/expired signature, user/company, or hash returns 403 `{ message }`. First success sets the user verification timestamp, company `status=active`, and onboarding `complete`, returning 200 `{ "message": "Email verified and company activated successfully." }`. A valid repeat/non-activating request returns 200 with `Email verification is already complete or company activation is unavailable.`

Laravel currently generates the normal named-route URL. Deployment must route that signed URL to the API or proxy it without changing signed host/path/query; the frontend cannot reconstruct an absolute signature.

### `POST /resend-verification` (public; 3/minute/IP)

Request `{ "email": "ayesha@example.com" }`; required email max 255, trimmed/lowercased. Always returns 200 with the non-enumerating message `If the registration is pending verification, a new verification email has been sent.`

## Authentication and profile

| Method/path | Request and response | Access |
|---|---|---|
| `POST /login` | Required email and string password; 200 `{ message,user,token }` | Public, 5/minute; active user, operational company, verified email. Invalid/unavailable: 401; unverified: 403. |
| `POST /forgot-password` | Required email; always 200 with a generic `{ message }` after valid input | Public, 5/minute; sends only for active platform users or active users in operational companies. |
| `POST /reset-password` | `email`, `token`, `password`, `password_confirmation`; password min 8 with letters/numbers; 200 `{ message }` | Public, 5/minute; eligible account and valid unexpired one-use broker token required. |
| `POST /logout` | 200 `{ message }`; deletes current token | Sanctum |
| `GET /me` | 200 `{ user }`; company users include backend-authoritative `roles`, `effective_permissions`, and a minimal `company` identity | Sanctum; active platform user or operational company user |
| `PUT /me` | Profile subset; 200 `{ message,user: UserResource }` | Active company user or company-less Platform Super Admin |
| `PUT /me/password` | `current_password`, `password`, `password_confirmation`; new password min 8 with letters/numbers; 200 `{ message }` | Active company user or Platform Super Admin; wrong current password 422; other tokens revoked |

Profile fields: `first_name`/`last_name` required when present, string max 100; `name` required when present, max 255; `email` required when present, email max 255 and unique except self; `phone` and legacy `department` nullable strings max 30/100. Tenant, password, role(s), permissions, status, and remember token are prohibited.

Login returns the authenticated user and token, while the frontend treats `/me` as the authoritative identity refresh. Company identities include company-scoped roles and effective permission names evaluated with the authenticated company team context. The company summary contains only `id`, `name`, and `status`.

Protected 403 responses that specifically report unavailable account access, a missing/invalid company assignment, or suspended company access clear the stale browser session and show a generic restriction notice on Login. Ordinary authorization 403 responses do not clear authentication; backend permissions and policies remain authoritative.

## Company profile

`GET /company` requires `company.view`, returning `{ data: Company }`. `PUT|PATCH /company` requires `company.update`, returning `{ data: Company, message }`. Shape: `id,name,email,phone,address,city,state,country,postal_code,website,logo,currency,timezone,created_at,updated_at`.

Update fields are optional: name required string max 255 when present; nullable email (email/max 255), phone (max 30), address (max 2000), city/state/country (max 100), postal_code (max 30), HTTP(S) website (max 255), logo string (max 255); currency required 3-character string and timezone valid when present. IDs, status, subscription, trial, and slug are prohibited.

Statuses: company `pending_verification|active|suspended`; onboarding `pending_verification|complete`; subscription `trial|active|suspended`.

## Users

All endpoints are tenant-scoped.

| Method/path | Contract | Permission |
|---|---|---|
| `GET /users` | Filters: search; `Active|Inactive|Suspended`; role; integer department_id; sort `name|created_at`; direction; page; per_page 1..100. `{ users: UserResource[], meta }` | `users.view` |
| `POST /users` | Required first_name, last_name, unique email, password min 8, role; nullable phone/legacy department. 201 `{ message,user }` | `users.create` + `roles.assign`; caller may grant only permissions held |
| `GET /users/{id}` | `{ user: UserResource }` | `users.view` |
| `PUT|PATCH /users/{id}` | Profile subset; password/role/status/security fields prohibited. `{ message,user }` | `users.update` |
| `PATCH /users/{id}/status` | `{ status: "Active"|"Inactive"|"Suspended" }`; `{ message,user }` | company_admin + `users.update`; last active admin protected |
| `DELETE /users/{id}` | `{ message }`; self and last active admin protected | `users.delete` |
| `PUT /users/{id}/roles` | `{ roles: string[] }`, min 1, distinct tenant names; `{ message,data:{user_id,roles} }` | `roles.assign`; grant subset and last admin rules apply |
| `PUT /users/{id}/department` | `{ department_id: integer|null }`, key required; `{ message,data:{user_id,department_id} }` | `departments.assign`; department must be active/current tenant |

Create accepts aliases `admin -> company_admin`, `supervisor -> site_supervisor`. Its response user contains `id,first_name,last_name,email,phone,role,status,department,roles`; legacy role is `admin|supervisor|client`.

## Roles and permissions

Role shape: `{ id,name,permissions:string[] }`.

| Method/path | Contract | Permission |
|---|---|---|
| `GET /roles` | `{ data: Role[] }` | `roles.view` |
| `POST /roles` | `{ name,permissions }`; 201 `{ data: Role }` | `roles.create`; all grants must be held |
| `GET /roles/{id}` | `{ data: Role }` | `roles.view` |
| `PUT|PATCH /roles/{id}` | complete name/permissions payload; `{ data: Role }` | `roles.update`; all grants must be held |
| `DELETE /roles/{id}` | `{ message }` | `roles.delete` |
| `GET /permissions` | `{ data: { group: string[] } }` | `roles.view` |

Role name: required, max 125, tenant/guard unique, `^[a-z][a-z0-9_]*$`, not `platform_super_admin`. Permissions is a required array of catalog strings. `company_id` prohibited. `company_admin` cannot be updated/deleted.

Catalog:

- dashboard: `dashboard.view`
- projects: `projects.view`, `projects.create`, `projects.update`, `projects.delete`, `projects.assign`, `projects.budget.view`
- site_reports: `site_reports.view`, `site_reports.create`, `site_reports.update`, `site_reports.delete`, `site_reports.approve`
- site_photos: `site_photos.view`, `site_photos.upload`, `site_photos.delete`
- photos: `photos.view`, `photos.create`, `photos.update`, `photos.delete`, `photos.approve`
- materials: `materials.view`, `materials.create`, `materials.update`, `materials.delete`, `material_categories.manage`, `measurement_units.manage`
- inventory: `inventory.view`, `inventory.create`, `inventory.update`, `inventory.opening_stock`
- suppliers: `suppliers.view`, `suppliers.manage`
- material_deliveries: `material_deliveries.view`, `material_deliveries.create`, `material_deliveries.update`, `material_deliveries.receive`, `material_deliveries.cancel`
- material_consumptions: `material_consumptions.view`, `material_consumptions.create`, `material_consumptions.update`, `material_consumptions.post`, `material_consumptions.cancel`
- stock_adjustments: `stock_adjustments.view`, `stock_adjustments.create`, `stock_adjustments.update`, `stock_adjustments.post`, `stock_adjustments.cancel`
- inventory_reports: `inventory_reports.view`, `inventory_reports.view_company`, `inventory_reports.view_movements`, `inventory_reports.view_alerts`
- labor: `labor.view`, `labor.manage`; expenses: `expenses.view`, `expenses.create`, `expenses.update`, `expenses.delete`; payments: `payments.view`, `payments.manage`
- users: `users.view`, `users.create`, `users.update`, `users.delete`
- roles: `roles.view`, `roles.create`, `roles.update`, `roles.delete`, `roles.assign`
- company: `company.view`, `company.update`
- departments: `departments.view`, `departments.create`, `departments.update`, `departments.delete`, `departments.assign`

Seed roles: `company_admin` (all), `site_supervisor` (catalog-defined operational subset), `client` (dashboard/project/site-report/site-photo/payment/photo view). Company/user/role/department authorization is inline in controllers; registered policies cover project/inventory/supplier/delivery/consumption/adjustment/report/photo domains and add tenant, membership, and role constraints.

## Departments

Shape: `{ id,name,code,description,status,created_by,created_at,updated_at,employee_count }`; status is `Active|Inactive`.

| Method/path | Contract | Permission |
|---|---|---|
| `GET /departments` | Search; status; sort `name|code|created_at`; direction; page; per_page 1..100. `{ data: Department[],meta }` | `departments.view` |
| `POST /departments` | Required name max 125 and code max 50 matching `^[A-Za-z0-9_-]+$`; nullable description max 2000; optional status. Name/code case-insensitively unique in active tenant rows. 201 `{ data,message }` | `departments.create` |
| `GET /departments/{id}` | `{ data }` | `departments.view` |
| `PUT|PATCH /departments/{id}` | Optional name/code/description; status prohibited. `{ data,message }` | `departments.update` |
| `PATCH /departments/{id}/status` | `{ status }`; `{ data,message }` | `departments.update` |
| `DELETE /departments/{id}` | Soft delete, assignments preserved; `{ message }` | `departments.delete` |
| `GET /departments/{id}/users` | Optional page/per_page 1..100; `{ users: UserResource[],meta }` | `departments.view` |

Pagination meta is `{ current_page,last_page,per_page,total }`. Missing tenant resources return 404, permission failures 403, validation/protected fields 422, and throttling 429. Frontend visibility is not authorization; Laravel remains authoritative.

The Step 2.3 frontend follows these contracts directly: user role payloads contain role names, role permission payloads contain catalog names, and department assignment uses `{ department_id: integer|null }`. No company-management form sends `company_id` or platform privilege fields.

## Projects management

All project routes require an authenticated operational company context. Listing additionally requires `projects.view` and is tenant-scoped; non-`company_admin` identities receive only projects to which they are assigned. Project resources expose `id`, supported descriptive/address/date fields, status, progress, audit IDs/timestamps, and team summary. `budget` and `currency` are conditionally omitted unless the policy grants `projects.budget.view`, including for clients.

| Method/path | Contract | Access |
|---|---|---|
| `GET /projects` | Server filters `search,status,date_from,date_to`; sort `name,code,status,start_date,expected_end_date,created_at`; direction and pagination. Returns `{data,meta}`. | `projects.view` plus assignment/policy scope |
| `POST /projects` | Supported project descriptive, address, date, and optional budget fields. Server owns company, currency, status=`planning`, progress=0, and audit fields. | `projects.create` |
| `GET /projects/{id}` | `{data: ProjectResource}` or tenant-safe 404. | `projects.view` plus project policy |
| `PUT\|PATCH /projects/{id}` | Supported descriptive, address, date, and budget fields only. | `projects.update`; clients denied by policy |
| `DELETE /projects/{id}` | Soft archives the project. | `projects.delete`; company-admin policy required |
| `PATCH /projects/{id}/status` | `{status}` using the backend transition graph. | `projects.update`; clients denied |
| `PATCH /projects/{id}/progress` | `{progress_percentage: integer 0..100}`; does not implicitly complete a project. | `projects.update`; clients denied |
| `GET /projects/{id}/team` | Internal viewers receive `data` rows with `id,name,email,phone,status,roles,assignment_type,assigned_at` and `meta.can_manage_team`. Assigned clients receive `data` rows with exactly `name,responsibility`, with no IDs, contact details, account fields, or metadata. Responsibility is a display label derived from the project assignment. | `projects.view` plus project-view policy. Clients must also be explicit same-company project members. Inaccessible and foreign projects return 404. |
| `PUT /projects/{id}/team` | Full replacement `{members:[{user_id,assignment_type}]}`. Types: `member`, `supervisor`, `client`; only active same-company role-eligible users. | `projects.assign` plus the same-company administrator policy. Client identities and project managers who fail the administrator policy receive 403 on visible projects. Foreign projects return 404. |
| `GET /projects/{id}/overview` | Safe overview with policy-conditional budget. | `projects.view` plus project policy |

Client roster access remains read-only for an identity that also holds another role. The responsibility labels are `Team member`, `Supervisor`, and `Client`.

Statuses are `planning`, `active`, `on_hold`, `completed`, and `cancelled`. Allowed transitions are planning→active/cancelled, active→on_hold/completed/cancelled, and on_hold→active/cancelled. Completed and cancelled are terminal. Generic create/update forms prohibit `company_id`, currency, ownership/audit fields, status, progress, members, and team.

## Task checklist

Under `/api/v1/tasks/{taskId}/checklist`, GET returns an unpaginated `{ data: [...] }` ordered by position and ID. POST accepts `{ title }` and returns 201. PATCH on `/{itemId}` returns 200 and uses `{ title }` for rename or `{ is_done }` alone for completion. DELETE on `/{itemId}` returns an empty 204. PATCH on `/reorder` returns the updated collection and requires `{ item_ids }` containing every current item exactly once. The UI refreshes on reorder validation conflicts. Reads require task visibility. Structural writes require `projects.edit` and project update access. Completion also accepts `tasks.complete` with project update access. Checklist operations leave task progress and status independent.

## Task comments

Under `/api/v1/tasks/{taskId}/comments`, GET returns `{ data, links, meta }` ordered by creation time and ID. The drawer requests 15 items per page. POST on the collection and PATCH on `/{commentId}` accept just `{ comment }` up to 5,000 characters and return wrapped resources with 201 and 200 respectively. DELETE on `/{commentId}` returns an empty 204. The response supplies the author ID. Reads require task visibility. Participants can create and manage their own comments, and project editors can manage any comment on the task. Laravel checks project update access on writes.

## Task attachments

Under `/api/v1/tasks/{taskId}/attachments`, GET returns `{ data, links, meta }`, newest ID first, with 15 items per page in the drawer. Multipart POST accepts `file` up to 10 MB and optional `category` up to 50 characters and returns 201. GET on `/{attachmentId}` returns metadata. Its `/preview` and `/download` subpaths stream private bytes and require the current bearer token. Only JPEG, PNG, and WebP can be previewed. DELETE on `/{attachmentId}` returns 204, or a retryable 503 if storage cleanup fails. Reads require task visibility. Uploads require project editor access. Deletes also allow the uploader if they have participant access. Laravel checks project authorization and validates the file extension and detected MIME.

## Task activity

`GET /api/v1/tasks/{taskId}/activity` returns `{ data, links, meta }` ordered by creation time and ID, both descending. The Drawer requests 15 items per page. Entries provide the event, description, optional actor, timestamp, changed fields, and before/after values. The UI displays an allowlist of status, priority, dates, progress, and hours. Reads require `tasks.view` and project visibility.

### Drawer integration acceptance

S4.14.7 verified these contracts in source. Drawer reads require `tasks.view` and a visible project. Laravel resolves child resources through the selected task. Status-authorized users can toggle a checklist item with just `is_done`. Comment ownership and attachment uploader exceptions require participant access. The frontend applies effective permission gates and Laravel evaluates project access on each write.

Drawer reads use company, user, and task query keys, plus page and page size for paginated sections. Successful section writes refresh their own section. Task writes refresh Activity, and task deletion evicts detail and all Drawer sections for that task and identity. Private attachment bytes use authenticated requests outside the query cache.

Acceptance is **PARTIAL**. Authenticated read-only browser checks, rendered viewport and theme checks, and controlled live HTTP verification remain pending.

The authorized 2026-12-01 live run superseded that status and is **BLOCKED** on HTTP private-storage isolation. On the disposable database, checklist create returned 201, rename, completion, and reorder returned 200, invalid reorder returned 422, and delete returned an empty 204. Comment create, edit, and delete returned 201, 200, and empty 204. The viewer read all sections, the status-only actor toggled completion, and denied writes returned 403. Cross-tenant requests for a task, child records, streams, and activity returned 404. The comments, attachments, and activity APIs each returned a 15-item first page and a one-item second page.

PNG preview and PDF download returned 200 with the expected MIME, bytes, and dispositions. Upload returned 201, invalid extension, MIME, and size returned 422, document preview returned 415, and synthetic PDF deletion returned an empty 204. The storage audit later found that the HTTP worker had used the normal private disk. These attachment responses establish API behavior but do not qualify as isolated acceptance evidence. No further writes were attempted after that finding.

S4.14.7.5 reran the attachment lifecycle in the disposable HTTP disk. PNG, JPEG, WebP, and PDF uploads returned 201 with byte-for-byte storage verification. The three image previews and all four downloads returned 200. Invalid extension, MIME mismatch, and oversize returned 422. PDF preview returned 415, viewer upload and peer delete returned 403, and cross-tenant streams returned 404. Editor and synthetic participant-uploader deletion returned empty 204 responses. In Edge, cancel sent no DELETE. A controlled 503 retained the row, and retry returned an actual 204 and recovered from page two to page one after fresh metadata. The 503 was injected at the browser transport boundary. Attachment storage itself was left intact for this failure check.

## Project Schedule

All Schedule paths are nested under `/projects/{projectId}` in `/api/v1`. Reads require `projects.view` and project visibility. Mutations require `projects.edit` and Laravel's project update policy. The authenticated Axios client unwraps Laravel's `data` envelope and forwards cancellation signals on reads.

| Resource | Methods and suffixes | Contract |
|---|---|---|
| Phases | GET/POST `/phases`, PATCH/DELETE `/phases/{phaseId}` | List uses server sequence. Create/update accept name, description, dates and status. Sequence and progress are server-owned. |
| Defaults and order | POST `/phases/apply-defaults`, PATCH `/phases/reorder` | Defaults add ten server-defined phases to an empty project. Reorder sends every current ID once in `{phase_ids: [...]}`. Both return ordered collections. |
| Milestones | GET/POST `/milestones`, GET/PATCH/DELETE `/milestones/{milestoneId}` | List uses server due-date order. A null `phase_id` clears association. Completing without a date uses Laravel's default, and reopening clears the date. |

Creates and defaults return 201, reads and updates return 200, and deletes return 204 with an empty body. Expired sessions use the shared 401 handling. Denied or inaccessible resources return 403 or 404. Dependency and duplicate-default conflicts return 409. Laravel 422 field errors appear in the relevant form. Reorder refetches before saving and rejects an observed stale draft. The API has no order version, so a same-membership reorder between that read and the write remains possible.

## Tasks lists

Task responses retain `assigned_to` and `created_by` and include nullable `assignee` and `creator` summaries. Each available summary contains a same-company display name. Authorized internal project viewers may also receive a project `responsibility`, or a `company_role` label for a Company Admin or Project Manager without a project responsibility. Client summaries contain only the display name of a current project member.

`GET /api/v1/tasks` returns the caller's visible tasks. `GET /api/v1/projects/{id}/tasks` scopes the same list to a visible project. Both require `tasks.view` and return `{ data, links, meta }`. The frontend sends `search`, `status`, `priority`, inclusive due-date bounds `date_from` and `date_to`, and `page`, `per_page`, `sort`, and `direction`. It sends `project_id` only on the global list. The list defaults to 15 rows sorted by position ascending. Supported frontend sort fields are `position`, `due_date`, `start_date`, `created_at`, and `title`.

Task responses include a nullable `project` summary containing only `id` and `name`. Laravel loads it for callers with `projects.view` and access to the task's project in their company. Task views read project, assignee and creator names from these summaries. Project-scoped phase name lookups are unchanged. Task reads pass TanStack Query's cancellation signal to the shared Axios client.

`POST /api/v1/projects/{id}/tasks` returns 201 with `{ data: task }`. Laravel checks `tasks.create` and project update access, plus `tasks.assign` for a non-null assignee and `tasks.complete` for a non-`todo` initial status. The client omits assignment and status keys when their permissions are absent. Laravel owns completion progress and timestamps, project and company scope, and initial position.

Task details use cancellable `GET /api/v1/tasks/{taskId}` and return `{ data: task }`. `PATCH /api/v1/tasks/{taskId}` sends changed fields only. Laravel checks `projects.edit` for general edits, `tasks.assign` when `assigned_to` is present (including null), and `tasks.complete` when `status` is present. All writes also require project update access. The standalone `PATCH /api/v1/tasks/{taskId}/status` accepts only status. Laravel sets completion progress and timestamp, and resets progress on reopening unless a generic edit supplies new progress. `DELETE /api/v1/tasks/{taskId}` soft-deletes and returns an empty 204.

The backend also accepts `phase_id`, `milestone_id`, and `assigned_to` on list reads. The current frontend exposes none of those filters. Task details do not advertise per-project write capabilities. The frontend applies effective permission gates and handles Laravel's final project-level authorization response.

Kanban uses the same GET endpoints with one fixed status and one page of 15 tasks per column. Each column shows its filtered total from `meta.total` and navigates independently using Laravel page metadata. List and Kanban share task creation, detail, edit, delete, and status requests. Column membership, position, and completion progress come from refreshed server reads. The status endpoint has no optimistic version precondition.

Kanban drag-and-drop submits the existing status PATCH for valid cross-column drops using the task's actual project ID for cache refresh. The frontend refreshes the scoped task queries after a 404 or uncertain network result. The status request contains only `status`.

S4.15.5 live evidence used only `construction_kanban_dnd_acceptance`. The actual worker and CLI verified separate storage, staging, and cache. Incorrect database and storage settings returned 503 during preflight. The first mouse move sent one status-only PATCH and returned 200, holding its source card until release of the intercepted request. Keyboard and emulated touch moves returned 200. The two phase tasks took phase and project progress from 50% to 100% in MariaDB, API responses, and rendered views. Reopening cleared the completion timestamp and brought task progress to 0% and phase and project progress to 50%. Each persisted change generated one status activity entry. The primary task had six status changes and six matching events at closeout.

Actual denied and cross-tenant writes returned 403 and 404. Controlled 422, 404, and network failures verified feedback and refresh behavior without false success. The Change Status dialog rejected overlapping submission while a drag request was pending. A successful global-board response held across logout did not populate the next identity's cache or show stale success.

Columns refresh independently and can briefly reflect different server snapshots. The global board can mix tasks across authorized projects. Each board load uses at most four bounded column requests, and manual card reordering remains deferred.

Calendar uses the existing task GET endpoints with inclusive month bounds in `date_from` and `date_to`, ordered by due date ascending. It requests 100 rows per page, allows up to three pages on demand, and shows the unique loaded count against Laravel's `meta.total`. Month queries share the identity- and scope-specific task-list invalidation prefixes.

Calendar actions reuse the existing task write endpoints and identity-scoped invalidation. Both old and new due-date contexts in scope are marked stale, and the active month refetches its loaded pages within the three-page limit. Calendar never changes task dates or progress locally.

## Daily site reports

Report details, mutations and workflows remain project-nested and tenant-scoped. The read-only GET /daily-reports collection supports reports across accessible projects without project fan-out. The caller needs daily_reports.view; non-administrators only see assigned projects and clients receive only approved, client-visible reports. No aggregate totals are derived from paginated report rows.

| Method/path | Contract |
|---|---|
| `GET /projects/{id}/daily-reports` | Filters: `search` (title), `date`, `date_from`, `date_to`, `status`, sort `report_date|created_at`, direction, page, per_page 1..100. Returns `{data,meta}`. Clients receive only approved, client-visible reports. |
| `POST /projects/{id}/daily-reports` | Creates a draft. Required `report_date`, `title`, `work_completed`, and present `workers` array; optional content fields and progress. One active report per project/date. |
| `GET /projects/{id}/daily-reports/{reportId}` | Returns one policy-visible report. Client resources omit review identity/notes. |
| `PUT|PATCH /projects/{id}/daily-reports/{reportId}` | Updates supported content only while draft/changes-required and policy-editable. Workforce replacement recalculates the server-owned total. |
| `POST .../{reportId}/submit` | Draft/changes-required to submitted; caller needs update permission and submit policy. |
| `POST .../{reportId}/review` | `{action: approve|request_changes, review_notes?}`; notes required for changes. Creator cannot review own report. |
| `PATCH .../{reportId}/visibility` | `{is_client_visible:boolean}`; company admin policy and approve permission; only approved reports may become visible. |
| `DELETE .../{reportId}` | Company-admin policy soft deletion with delete permission. |

Content fields are `report_date`, `title`, `work_completed`, `work_in_progress`, `issues`, `delays`, `delay_reason`, `weather_conditions`, `general_notes`, `progress_percentage`, and `workers`. Worker types are `mason`, `helper`, `electrician`, `plumber`, `carpenter`, `painter`, `steel_fixer`, `operator`, and `other`; counts are nonnegative integers. The server owns company/project IDs, total, status, visibility, creator/submitter/reviewer fields, and timestamps. No past/future date restriction or report attachment contract exists.

## Site photos

Photo detail, file and mutation APIs remain project-nested; the read-only GET /site-photos collection also supports accessible projects. `GET /projects/{id}/photos` supports caption search, exact/date-range filters, `time_category`, management-only `approval_status`, server sort, and pagination. Clients receive only approved, explicitly client-visible photos. The standalone gallery remains project-only; the dashboard uses the authorized paginated photo collection.

`POST /projects/{id}/photos` accepts multipart `photo`; `POST /projects/{id}/photos/batch` accepts `photos[]` with 1–10 files. Shared metadata is required `photo_date` and `time_category` (`morning|afternoon|evening`), plus nullable `caption` (255), `description` (5000), and same-project `daily_site_report_id`. Files must be images with JPG/JPEG, PNG, or WebP MIME/extension and at most 10,240 KB each. Laravel stores randomized names on the private local disk and owns tenant, project, uploader, storage, approval, visibility, and review fields.

`GET /projects/{id}/photos/{photoId}` returns safe metadata. `GET .../{photoId}/file` requires authentication and policy visibility, streams private bytes with `private, no-store` and `nosniff`, and returns no storage URL. The frontend therefore fetches blobs through the bearer-authenticated client and uses revocable object URLs.

`PATCH .../{photoId}` updates supported metadata. `POST .../{photoId}/review` accepts `approve|reject` with notes required for rejection. `PATCH .../{photoId}/visibility` controls approved-photo client visibility. `DELETE .../{photoId}` soft-deletes the record while retaining the private file. `GET /projects/{id}/daily-reports/{reportId}/photos` returns policy-safe associated photos.

## Materials and project inventory

## Clients and project assignment

`/clients` provides tenant-scoped paginated CRUD for business client records and uses `clients.view|create|update|delete`. Client records are business entities with an explicit nullable unique user link. New-client creation provisions a linked User atomically after the required migration; no emails or invitations are sent. Search covers client name, company name, email and phone. A client with any non-deleted linked project cannot be deleted.

`GET /clients/lookup?search=&selected_id=&limit=` is available to users with `projects.create` or `projects.edit`; it returns only minimal same-company active client identity for the project selector and does not require `clients.view`. Project create/update accepts nullable `client_id`, validates it against an active same-company client, and project resources include minimal client identity.

## Project portfolio completion

`GET /projects` supports server-owned search, status, `project_manager_id`, sorting and pagination. Non-Company-Admin identities receive only projects where they have a `project_user` membership; detail, team read and downstream project-nested APIs retain the same policy boundary. `GET /projects/managers` returns active project managers attached to projects visible to the caller.

Project `code` is optional on create. When omitted, Laravel allocates a company-scoped `PRJ-0001` style code through a locked counter row inside the project creation transaction. Explicit codes remain supported and case-insensitively unique among active projects. Existing codes are unchanged.

`GET /projects/archived` and `POST /projects/{id}/restore` require `projects.restore`. Archive and restore preserve memberships and dependent history; there is no permanent deletion endpoint. Restoration returns 422 if an active project now uses the archived code. Project resources include minimal client and assigned project-manager identity, backend-authorized budget/currency, and a literal `spent: "0.00"` placeholder until the expense module supplies an authoritative aggregate.

`/materials` provides tenant-scoped catalog CRUD using category and measurement-unit IDs. Clients are denied catalog access and supervisors are view-only. `/projects/{id}/inventory` returns backend-calculated current stock, minimum levels, overview metrics, opening-stock state, and immutable transaction history. Quantities are decimal strings using unit precision; browser payloads never include company IDs or balances.

Laravel also exposes supplier-backed delivery, consumption, adjustment, and inventory-reporting document workflows. Transfers do not exist. The current frontend does not simulate these multi-step posting workflows with direct balance edits.

## Personal account

These endpoints require an authenticated active account but do not require company context, so both company users and Platform Super Admins can use them.

| Method/path | Contract | Security behavior |
|---|---|---|
| `GET /me` | `{ user: UserResource }` | Returns the authoritative identity, company, roles, permissions, and platform flag. |
| `PUT /me` | Optional `first_name,last_name,name,email,phone,department`; `{ message,user }` | Company IDs, passwords, statuses, roles, permissions, and platform privilege fields are rejected. |
| `PUT /me/password` | Required `current_password,password,password_confirmation`; password min 8 with letters and numbers; `{ message }` | Throttled to 5/minute. Verifies the current password, hashes the replacement, retains the calling token, and revokes all other tokens. |

Validation errors are returned as JSON 422 field errors. Password values are never returned or written to activity properties. A suspended company user remains blocked by account access middleware; allowing company-less Platform Super Admins does not bypass active-account checks.

## Browser token security

The current frontend stores the opaque Sanctum bearer token in `sessionStorage`. This limits persistence to the browser tab/session and the Axios interceptor clears it on protected 401 responses, but JavaScript-readable storage remains exposed if an XSS vulnerability executes in the origin. Active source does not use raw HTML injection or log credentials/tokens. Migrating to HttpOnly cookies is intentionally out of scope and would require coordinated Sanctum stateful-domain, CORS credential, CSRF-cookie, session-cookie, and Axios `withCredentials` changes.

## S7 material requests and stock ledger

Material request approval is non-posting. `POST /v1/material-requests/{id}/issue` posts positive `material_issued` quantities with direction `out`; `POST /v1/material-requests/{id}/return` posts `material_returned` with direction `in`. Both use UUID idempotency keys. `POST /v1/inventory-transfers` atomically posts a linked `transfer_out`/`transfer_in` pair. Do not retry a timed-out stock mutation with a new key; reload state or reuse the same key.

### Client selector lookup limits

The existing GET /clients/lookup endpoint accepts search (max 255 characters), selected_id and limit (1-50); it returns a bounded data array without pagination metadata or a page/cursor parameter. Search checks name and company_name across the tenant directory, not only assigned clients. selected_id without search restricts results to that selected ID; with search it adds that ID to matching candidates before the limit is applied.

The single project Client combobox requests search plus limit=50, omits selected_id for directory results, and displays existing selection from authorized project data. The adapter accepts an optional AbortSignal without changing URL/payload conventions. A full 50-row response prompts search refinement. Exhaustive browsing and discovering every collision beyond the result cap are unsupported by the current API; no Load more action or invented pagination is implemented.

## Authorized report collection

GET /api/v1/daily-reports uses auth:sanctum, account.access and company.context middleware plus daily_reports.view request authorization. Optional project_id must identify a tenant project accessible under the existing Project.accessibleTo scope; an inaccessible or unknown project returns 404. Report company scope, accessible non-archived project scope, and existing client visibility restrictions apply before pagination/counts. Optional search (max 255 characters) filters report title using the existing partial-match convention; status accepts the established draft/submitted/approved/changes_required values. Both apply before counting/pagination and do not weaken client visibility. Optional date_from/date_to (YYYY-MM-DD, inclusive) filter report_date; reversed ranges return 422. Page is >=1; per_page is 1..100 with default 4. Ordering is fixed report_date DESC, id DESC. Response is data plus meta {current_page,last_page,per_page,total,from,to}. Each preview contains id,title,report_date,status,total_workers_present (the stored server-authoritative total), project {id,name,code}, optional creator {id,name}, and summary (up to 280 characters from existing work_completed, falling back to work_in_progress). It excludes workforce and private review metadata. Nested endpoints and mutation permissions are unchanged.

## Authorized photo collection and dashboard All time

GET /api/v1/site-photos uses auth:sanctum, account.access, company.context and photos.view authorization. Optional project_id must be an accessible, active tenant project (otherwise 404). The query scopes photo ownership and related Project.accessibleTo before counts/pagination; clients receive only approved and client-visible photos, matching nested endpoints. Optional date_from/date_to filter photo_date inclusively, with YYYY-MM-DD validation and ordered ranges. Page starts at 1; per_page is 1..100, default 3. Ordering is photo_date DESC, id DESC. Response data contains id, caption, photo_date, time_category and authorized project {id,name,code}; meta contains current_page,last_page,per_page,total,from,to. It never returns storage paths, public file URLs or tokens. Existing project-nested file delivery remains authoritative.

Dashboard defaults are All projects / All time. All time omits date_from/date_to for both collections and the selected-project material-consumption summary, whose existing API already supports an unbounded date scope. Bounded periods map to report_date, photo_date and consumption_date respectively. No minimum/maximum sentinel dates are sent. Other KPI definitions remain unchanged.

## Dashboard inventory collection

GET /api/v1/inventory uses auth:sanctum, account.access, company.context and inventory.view authorization; clients remain excluded under existing ProjectInventoryPolicy rules. Optional project_id must be accessible within the active tenant (404 otherwise). Reported inventories are restricted by tenant and an authorized Project.accessibleTo subquery before counts/pagination. No project fan-out or full project-ID preload is used. Page >=1 and per_page 1..100 are supported, with default 4. Date parameters are not supported: this is a current stock snapshot.

InventoryReportingService.stockQuery supplies the existing signed SUM of inventory_transactions, exact unit precision and minimum thresholds; decorate supplies unchanged negative_stock_anomaly/out_of_stock/low_stock/healthy semantics. The service accepts either its existing array of project IDs or an Eloquent project subquery; ledger arithmetic and writes are unchanged. Stable ordering prioritizes negative balances, zero balances, then positive quantities at/below a positive minimum, followed by other stock; ties use material_name, project_id and inventory_id ascending. Response data contains inventory_id, project, material, measurement_unit, current_stock, minimum_stock and stock_status; meta contains current_page,last_page,per_page,total. The preview resource reuses InventoryStockReportResource formatting, retaining null quantities/minimums as unavailable rather than zero. Existing nested inventory routes and mutations are unchanged.

## Daily Reports list - Step 16

The standalone list now uses GET /daily-reports for All projects and selected-project scope, with per_page=15. The collection retains fixed report_date DESC/id DESC ordering; DataTable client search/sort/pagination are disabled. Title search and status filtering are server-side; the page submits title text explicitly rather than filtering the loaded page. No new action or workflow endpoint is introduced. Detail/edit/delete still address each row's project-nested resource. Existing View/Edit/Delete availability and confirmed deletion are preserved; no list Submit/Review actions are added because none existed.

URL conventions use project, period=all|month|custom, date_from, date_to, search, status and page. Missing/invalid optional URL values fall back to valid defaults; a syntactically valid unauthorized project is retained for authoritative API rejection, never silently broadened. The Project combobox searches the existing GET /projects search endpoint with a 50-row bound, debounce and cancellation. Its initial options are not claimed to be the whole directory; users refine search when more results exist. This lookup requires existing projects.view; report collection access still requires only its established daily_reports.view and project policy scope.

## Client Accounts directory

GET /api/v1/clients/accounts is a read-only limited user collection under auth:sanctum, account.access and company.context. It requires both clients.view and existing users.view. clients.view previously authorizes business Client records only; no grant is changed or widened to staff/account access. Allowing clients.view alone to see login-account metadata remains a separate authorization decision.

Users must belong to the active company, be non-soft-deleted, and hold a role with name=client, guard_name=web and company_id equal to that company, through a same-company role pivot. Additional roles do not exclude them. Active, Inactive and Suspended accounts are included without status filtering. No business Client record or email/name matching is involved. Search (max 255) applies to name/email/phone before counts and pagination; page is >=1; fixed page size 15; stable ordering name ASC, id ASC. Response data contains only id,name,email,phone,status, with meta current_page,last_page,per_page,total,from,to. Empty/out-of-range pages have null from/to; clients correct an out-of-range current page.

The legacy /clients/accounts read endpoint remains supported, but the Clients page now uses the unified typed directory below. Project-client lookup and project assignment contracts remain unchanged. Existing account mutations remain on /users with their original permissions. New provisioning follows the explicit linked-client workflow below.

## S5 reports and site photos

The existing feature adapters use the shared authenticated Axios client. Cross-project collections share company and actor query keys with dashboard previews. Project lists, detail, history and associated photos add project and record keys where applicable. Successful writes invalidate the affected features using the same company and actor scope.

Report edits send changed fields. Changed collections send their full retained and new rows. Preserve activity IDs and snapshots in form state, and leave unavailable reference keys omitted unless the user explicitly clears a binding. Decimal inputs are serialized as strings. Server-controlled totals and snapshots are excluded from write bodies.

Gallery cards request protected thumbnails, details request previews, and the full-size viewer requests the original. Backend fallback can return original bytes for either variant. Image hooks cancel obsolete requests and revoke temporary object URLs. The PDF adapter returns a blob and the filename from Content-Disposition when the browser exposes that header. Cross-origin deployments without header exposure use the local filename fallback. The download mutation provides pending and error state for a future button, with production availability still governed by the backend. [S5 frontend API contract](../docs/S5_FRONTEND_API_CONTRACT.md)

## Linked client account creation

Schema prerequisite: 2026_11_13_120000_add_user_id_to_clients_table.php is prepared and now recorded as applied in the active database (read-only recheck). Nullable unique clients.user_id and the restrictive users.id foreign key were verified. The agent did not execute the migration. Deployments still missing it report schema_ready=false and reject provisioning with 503 after authorization checks. The combined Add Client form remains visible to actors with the required base permissions, with fields/saving disabled and a prerequisite notice until availability succeeds. Contact viewing remains clients.view-only; users.view is required solely for restricted account data, not for ordinary contact access or provisioning.

- GET /clients/account-options: clients.view OR clients.create OR clients.update; safe schema_ready/can_create/can_link/reason metadata, with actual role grant ceiling applied. No role grants or account identities are returned.
- POST /clients: requires clients.create AND users.create AND roles.assign and authority to grant every permission on the current company client role (guard web). Existing business fields remain; name,email,password,password_confirmation are required. Email is globally unique across users including deleted accounts; password uses the existing user-creation minimum of 8 characters and must be confirmed. Client contact and login email start equal. Response remains data ClientResource with authorized account metadata only.
- POST /clients/{id}/account: requires clients.update AND users.create AND roles.assign, same-company Client update policy and the same role ceiling. Accepts name,email,password,password_confirmation. Creates a new User for this explicitly selected unlinked contact; does not update contact name/email. Already linked returns 409, including before duplicate validation, with a second locked transactional check. No existing User is ever linked by email.
- Both writes create User (existing Hash::make, Active default, legacy role client), assign the existing same-company web client role and save clients.user_id atomically. No email verification timestamp, invitation, token or project membership is created. Audit payloads contain safe contact fields or field names/IDs; credentials are excluded. Duplicate email is a generic 422 email field error. Concurrent email uniqueness violations roll back and are translated after rollback; other failures roll back too.
- Server-owned tenant/link/role/permission/status/platform fields are prohibited. Contact PATCH prohibits password/confirmation and never changes login email, roles or status. Deleting a Client does not delete or disable User. The FK restricts permanent user deletion while a Client (including soft-deleted contact) still references it; the existing user-deletion conflict handler remains authoritative.
- ClientResource adds has_login_account (null before migration). Only users.view can receive account {id,email,status,deleted}; relations are fetched within the active tenant. Deleted users remain linked metadata rather than becoming eligible for replacement provisioning.
- GET /clients/directory: clients.view; server search by name/company/email/phone, existing supported sort/direction, stable type/id tie-breakers and default 15-row pagination. Rows explicitly type business_client or account_only. Business contacts show linked-account state. Account-only rows require users.view and the current tenant web client role/pivot, include non-deleted Active/Inactive/Suspended users with any additional roles, and exclude only explicit links to active same-tenant Clients. No email/name merging occurs. Account metadata also requires users.view. Account IDs are never used in contact mutation routes.

Clients directory is one table rather than account/contact tabs. Existing Users listing remains the authoritative User collection. Its mutations and provisioning invalidate the directory through the existing company/users prefix; contact, project-client lookup, project and dashboard caches are also invalidated where already applicable. Existing authentication, company status and email-verification restrictions remain unchanged. Verification-required companies will still block unverified new users; this phase provides no verification delivery or bypass.
