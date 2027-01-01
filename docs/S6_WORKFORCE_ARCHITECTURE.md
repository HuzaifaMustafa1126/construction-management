# S6 Workforce architecture

S6.1 audit documentation baseline on main at cf378a819fe1c07151ebee606c2e9c29fd0837e6. The read-only audit recorded MariaDB 10.4.32, construction_management, 50 tables and 51 applied migrations. Workforce permissions exist. S6.2 now supplies the isolated schema and models. Operational authorization is reserved for S6.3. The approved S6.2 decisions supersede the earlier options.

See [rules](S6_BUSINESS_RULES.md), [storage contract](S6_DATABASE_SCHEMA.md) and [delivery gates](S6_IMPLEMENTATION_PLAN.md). “Proposed” requires approval. Nothing here activates functionality.

## Boundaries and data flow

- A company owns a worker independently of users and project team membership. A dated assignment supplies eligibility and rate. One worker-day belongs to exactly one project once marked. No login creation or application user link.
- Planned Laravel company API under the existing version prefix. Workers list/create and individual detail/update, deactivate, soft-delete and restore. Project workers list/assign/close. Project attendance GET by date and transactional POST for the roster. Use a separate authorized correction operation. Attendance summary, history, monthly CSV/XLSX and authorized report prefill use the same scoped reads. Final request names and response envelopes belong to their API steps.
- Use scoped Eloquent models, Form Requests, policies, transactional services, explicit API resources and domain events following existing conventions. Validate IDs in scoped queries, then recheck eligibility under lock. Keep payroll out of all computations.
- React JavaScript under frontend/src/features/workforce. Compose lazy routes and permission-filtered navigation, a separate project Labour tab beside Team, and an attendance panel. Reuse centralized Axios, TanStack Query, DataTable, server filters, AppDrawer, AppDatePicker, TabNavigation, shared feedback and theme tokens. Native time inputs can use existing control styling. Use AppIcon through the registry.
- Key queries by company, user, project, date/range and filters. Clear caches and discard unsaved roster state on identity/tenant changes. Invalidate relevant roster, summaries, history and dashboard queries after writes. Keep protected downloads ephemeral. Preserve unsaved edits on conflicts for the same authorized identity only.

## Mandatory access sequence

1. Use auth:sanctum, account.access and company.context as in [API routes](../backend/routes/api.php). Resolve TenantContext and permission team before any lookup. Fail closed without a valid company, including platform administrators. Never accept ownership, actor or snapshot fields from payloads.
2. Apply [BelongsToCompany](../backend/app/Models/Concerns/BelongsToCompany.php) and explicit company predicates for joins, raw checks, soft-deleted lookups and batch operations. Verify company of project, worker, assignment, marker, correction actor and historical references. A foreign key alone does not validate access.
3. Require effective action permission plus authorized project. Scope by company **before** Project::accessibleTo, including the admin path. Verify project_user.company_id and current membership for non-admins. Clients cannot access individual workers or attendance, including via custom grants. Apply identical restrictions to search, selectors, history, summaries, prefill, dashboard and exports.
4. Company admins can access company records. Proposed non-admin directory scope is workers on accessible assignments, returning only visible assignments. New/unassigned discovery for managers needs approval. Until settled, restrict company-wide lookup to company admins. Keep archived history separately authorized.
5. Use consistent inaccessible-record responses. For a conflicting worker-day outside scope return a generic conflict for the submitted row without project, other worker details or marker. Avoid exposing existence through counts, search or validation. Apply server-side write allowlists and response projections.

## Default grants for S6.3

Use [PermissionCatalog](../backend/app/Support/Authorization/PermissionCatalog.php) with web guard and company teams. Columns mean workers.view, workers.manage and workers.mark_attendance. These are target defaults, not current effective grants.

| Role | View | Manage | Mark |
|---|---|---|---|
| Company Admin | Yes | Yes | Yes |
| Project Manager | Yes | Yes | Yes |
| Site Engineer | Yes | No | Yes |
| Site Supervisor | Yes | No | Yes |
| Quantity Surveyor | Yes | No | No |
| Accountant | Yes | No | No |
| Store Keeper | No | No | No |
| Client | No | No | No |
| Worker | No | No | No |

View covers safe roster and history. Manage covers register and assignments within scope with additional field checks. Mark covers first entry. Correction and export require independent authorization. Do not infer access from labor.* or a role label. React uses effective /me permissions and server capabilities. Every API must enforce its own policy.

**Rollout proposal.** Audit found Engineer and Supervisor with manage but without marking. In S6.3 update new-company defaults. Dry-run a company-by-company diff of role IDs, catalog versions, direct grants and effective unions. Separate verified untouched defaults from customized or uncertain roles. Obtain explicit review for additions and removals, including Supervisor marking. Apply only approved deltas under each team context transactionally. Preserve unrelated grants, direct permissions and custom roles. Record before/after permission IDs, actor and reversible change set. Clear permission caches, refresh /me, verify negative cases and repeat safely. Never blanket-sync roles. No S6.1 grant changes.

## Field access proposal, pending approval

Default deny beyond scoped basic identity, trade, status and permitted attendance counts. Names below are suggested additional capabilities, absent from the three approved strings. No automatic grants, including via wildcard admin defaults. Review admin catalog expansion before publishing new keys.

| Field/action | Proposed additional gate | Least-privilege starting audience |
|---|---|---|
| CNIC | workers.view_cnic and separate controlled edit | Designated company identity custodian only, masked unless expressly revealed |
| Phone | workers.view_phone | Authorized contact managers only |
| Default rate | workers.view_default_rate | Company rate custodians only |
| Project rate and rate snapshot | workers.view_project_rate | Authorized project rate approvers only |
| Remarks and correction details | workers.view_remarks | Authorized site reviewers on that project only |
| Corrections | workers.correct_attendance | Designated reviewer with view and project access, reason mandatory |
| Monthly export | workers.export_attendance | Explicitly authorized reporting users with view and scoped projects |

Require manage plus appropriate sensitive edit authorization for contact, identity and rate writes. Project rate confirmation requires rate access. Default-rate suggestion requires both rate scopes. A marker needs explicit remarks access to read or enter remarks. Preserve hidden fields on partial writes. Reject unauthorized fields. Omit CNIC, phones, rates, remarks and correction reasons from standard exports even for privileged users. Reauthorize downloads. Prevent plaintext sensitive values in logs, query strings, analytics, validation echoes, browser persistence or unscoped cache entries.

## Integrity choice

S6.2 implements company-qualified foreign keys and unique (company_id,id) indexes on projects and users. Global platform users without company ownership cannot act on a workforce record. DB consistency complements mandatory company context, project authorization and service-level eligibility checks. See [schema](S6_DATABASE_SCHEMA.md).

## Historical and audit boundary

Use the existing activity_log for sanitized event metadata only. It lacks a dedicated company column and generic logging alone does not guarantee complete, immutable or tenant-qualified revisions. The dedicated revision table is approved and included. Keep correction details in restricted storage, log only company, actor, subject ID, event, changed field names and correlation ID. Exclude rate snapshots, CNIC, phone and free text from general events and exception payloads. Never serialize whole models into logs.

## Account lifecycle

S6.2 approved actor retention: a user referenced by worker_attendance.marked_by, worker_attendance_revisions.original_marked_by or worker_attendance_revisions.corrected_by cannot be permanently deleted while referenced. Deactivate the account to revoke access. Preserve the original identities and return the existing HTTP 409 with full transaction rollback on blocked deletion. Existing rules still govern all other accounts. No cascade, nulling, reassignment or substitute accounts.

The existing account controller and service own deletion and deactivation. Restrictive keys also block changing a referenced actor’s company. No automatic role changes or platform exceptions. Assignment actors are system users. A worker record never creates a login.
