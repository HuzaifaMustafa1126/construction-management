# Frontend Architecture

See the [S5 final acceptance report](../docs/S5_FINAL_ACCEPTANCE_REPORT.md) for consolidated verification and the outstanding browser and deployment gates.

## Runtime

React 18 and Vite provide the SPA shell. React Router owns public, guest, platform, authenticated, and permission-aware routes. TanStack Query owns server state, React Hook Form and Zod own forms, and Zustand stores browser-only theme preferences.

The active application is JavaScript/JSX only. Runtime modules use `.js`, React components use `.jsx`, and the project has no TypeScript compiler configuration or direct TypeScript tooling dependencies. Historical files under `legacy-template/` are outside this maintained-source rule and are never imported.

## Source organization

- `src/api/`: the single Axios client and shared endpoint adapters.
- `src/components/`: reusable UI, table, and layout building blocks.
- `src/features/<feature>/`: pages, components, context, tests, and utilities owned by a business capability.
- `src/layouts/`: company and platform application shells.
- `src/routes/`: route guards and the complete lazy route registry.
- `src/lib/theme/`: shared theme state, provider, and CSS tokens.
- `src/App.jsx`: provider and router composition only.
- `src/main.jsx`: application bootstrap and global stylesheet imports.

The application currently has active features for auth, platform administration, dashboard, company, users, roles, departments, clients, projects, daily reports, site photos, profile, and settings. Business features own API exports, identity-scoped query hooks, runtime schemas, components, and lazy route pages. Empty feature placeholders are not created.

## Routing and authorization

`src/routes/AppRoutes.jsx` is the route registry and preserves all established URLs. Business pages remain lazy-loaded. `ProtectedRoute`, `GuestRoute`, and `PlatformRoute` provide presentation gating; backend authorization remains authoritative. Navigation uses effective permission names returned by `/me`, never role-name-only checks.

## State and API boundaries

`src/api/axiosClient.js` is the only active Axios instance. It attaches the session token and normalizes failures. `src/api/endpoints.js` defines shared resource calls without changing existing payloads or response handling. Auth and company identity live in `features/auth/context/AuthContext.jsx`; identity changes clear protected query cache.

Project list/detail/team query keys include the authenticated company and user IDs. `/projects`, `/projects/new`, `/projects/:id`, and `/projects/:id/edit` are lazy company-workspace routes gated by their corresponding effective permission; Laravel policies additionally enforce assignment and tenant access. The portfolio supports card/list presentation over the same server-filtered page, including project-manager filtering. Archived project listing and restoration require `projects.restore`; no permanent-delete UI exists. Project details retain Overview integrations and expose the authorized Team view as a separate tab.

Client list/detail query keys are company/user scoped. `/clients` CRUD routes use exact `clients.*` presentation permissions. Project create/edit uses the separate server-authorized client lookup endpoint so authorized project editors can search the complete tenant client directory without receiving general `clients.view` access.

Daily report query keys include company/user identity and project scope. The dashboard also uses the read-only authorized report collection, keyed by project/date/page parameters. `/daily-reports` now browses the authorized global collection with All projects / All time defaults; details and edit URLs retain that project as a query parameter so the nested resource can be addressed without inventing a global endpoint. Create, update, submit, review, visibility, and delete mutations invalidate identity-scoped report, project, and dashboard caches.

Site photo query keys likewise include company, user, and project identity. `/site-photos`, `/site-photos/upload`, and `/site-photos/:id` are lazy workspace routes. Private image bytes are requested through Laravel's authenticated file endpoint, converted to short-lived object URLs, and revoked on replacement/unmount. Project and report integrations query only their nested photo resources.

Assigned clients see display names and project responsibilities in the existing Team tab. Internal viewers retain the full roster used by Tasks assignee lookups. The Team tab enables management controls and the eligible-user query only when the Team response grants `meta.can_manage_team`. Roster queries include company, user, project, roles, and effective permissions.

## Project Schedule

Schedule mounts only when selected on the existing Project Detail route. Overview remains the initial tab. Project Detail links its tabs and panels and supports Left/Right, Home and End without changing the shared tab styling. Schedule keeps project phase progress read-only and supports phase CRUD, defaults and reorder, plus milestone CRUD and status changes.

Keys extend the existing `["projects", companyId, userId]` root with `["phases", String(projectId)]`, `["milestones", String(projectId), "list"]`, or `["milestones", String(projectId), "detail", String(milestoneId)]`. Schedule resets its form and draft state when project, identity, or edit permission changes. Phase mutations invalidate the exact phase list. Milestone mutations invalidate project milestone lists and mark updated detail stale or remove deleted detail. Opening an editor loads current detail. Edits do not invalidate dashboard or project progress caches.

The existing container breakpoint stacks the cards at smaller content widths. Schedule reuses shared controls and modal focus handling, with semantic colors and wrapping actions. Rendered verification at 1440, 1024, 768, 390 and 360px, including themes, focus and authenticated mutations, requires an authenticated browser session. Phase reorder has no server-side version check.

The S4.10.6 production build reports the size warning on the shared application entry chunk at roughly 501 kB minified. The entry includes shared dependencies such as Zod, Axios, React Hook Form, React DOM and TanStack Query. Project Detail remains a separate lazy chunk.

## Tasks lists

The lazy `/tasks` workspace page and the Tasks tab on `/projects/:id` use the same list and require `tasks.view`. The project tab mounts on selection and remains subject to project visibility. Task list query keys include company ID, user ID, global or project scope, and normalized API parameters. The list uses shared filters, badges, table, and server pagination patterns. Phase lookups remain project-scoped. Tasks display assignee and creator summaries from the task response, including when the global list spans projects.

Both Tasks views open the same create modal. The global view reuses the server-backed project picker and the project tab locks the project context. Creation refreshes the current identity's global and affected project task lists and project progress queries. Modal relationship lookups stay scoped to the selected project.

Edit and status dialogs fetch fresh, identity-scoped task details on demand. Editing reuses the create form with a fixed project. Row controls use effective permissions, with Laravel enforcing project-level write access. Successful mutations refresh the affected lists and detail, or remove detail after deletion. Changes that can affect progress also refresh the affected project's phase collection and progress views.

S4.11.5 acceptance is partial pending authenticated browser checks. The Tasks table's labeled, focusable region owns horizontal scrolling. Create and Edit use scoped scrollbar hiding on the scrollable dialog, with native scrolling retained. Rendered checks at 1440, 1024, 768, 390 and 360 px, across both modes and all three accents, and live authorization and mutation round trips remain pending.

The shared Tasks workspace defaults to List and offers a Kanban view. Both views reuse the same filters, except status selection stays with List. The active presentation owns its query subscriptions. Kanban mounts four status-scoped columns and resets their pages when its filters or project context change. It reuses the existing app theme and contains horizontal scrolling within the board. Both views share the New Task header action, row action renderer, dialogs, and mutation hooks. Identity-scoped task-list invalidation refreshes column results and totals after writes.

S4.15.2 adds board-local dnd-kit sensors, task handles gated by `tasks.complete`, and status-column targets. Dragging keeps the original card in place and uses a presentation-only overlay. A release or cancellation clears the gesture without sending requests or changing cached task order, counts, or page selections. The existing Change Status dialog remains available.

S4.15.3 connects valid cross-column drops to the existing task status mutation. The drag handle and Change Status dialog share an identity- and task-scoped pending guard. Cards and counts come from refreshed Laravel pages, and independent column page state stays with the Tasks workspace.

S4.15.5 controlled acceptance used an isolated Edge profile and the guarded `kanban_dnd_acceptance` environment. Rendered checks covered 1440, 1024, 768, 390, and 360 px across all 12 mode, accent, and density combinations at each width. Mouse, keyboard, emulated touch, edge scrolling, reduced motion, and focus passed. The accessibility tree exposed the named handle and destination announcement. Escape, Tab, held-key repeat, same-column drops, outside drops, and touch cancellation caused no unintended writes. The overlay did not intercept input. The desktop pointer and emulated touch checks used Edge input events.

The isolated run verified 15-item paging, source-page recovery on fresh metadata, retained destination and unrelated page selections, active filter retention, and destination heading fallback for a moved card outside the visible page. The Drawer showed the new status and Activity without reload and restored focus. The run also exercised the global and project task views, Schedule, Overview, Team, and existing task actions.

S4.15.5 controlled acceptance passed. The disposable schema was dropped after tenant and fixture ownership checks. Private storage and upload staging were empty. The isolated browser and servers were stopped and the verified temporary launcher directory was removed. Staging verification and the Appendix A tracker remain open for S4 release closeout.

S4.12.5 passed controlled live acceptance. Authenticated local Edge checks covered both boards at 1440, 1024, 768, 390 and 360 px in light and dark modes, blue, green and orange accents, and comfortable and compact densities. All four task dialogs fit and restored focus on dismissal at each width. Create and Edit retained hidden scrollbars and reachable controls. Live global and project list reads passed for each status, with totals matching the global board. Keyboard board scrolling and status selection were verified.

The isolated MariaDB run verified Create, changed-fields Edit, all four status transitions, and Delete with an empty 204 and detail-cache eviction. After reopening, a fresh response replaced invalidated page-two metadata and the column stayed on page two. A confirmed out-of-range page recovered to page one. The synthetic viewer's own-task write returned 403, cross-tenant requests returned 404, and signing out cleared writer task queries before the viewer signed in. The disposable schema was removed after verifying fixture ownership.

The shared Tasks workspace also offers Calendar. Its Monday-first month grid places tasks by due date and uses the browser's local civil date for Today. Calendar preserves its month while switching views. List and Kanban retain their page state until the corresponding filters or scope change. Calendar shares search, project, status, and priority, with the month controlling the date bounds and due-date order.

The Calendar keeps its selected date with the month in the shared workspace. Arrow keys move focus by day or week. Enter or Space selects a date, and crossing a month boundary gives the new month a valid default selection. The selected-day panel reads from the existing loaded month pages and shows incomplete counts explicitly. It may reuse an authorized team lookup for one known project.

Calendar reuses the Tasks header's New Task action with an editable due date initialized to the selected day. The selected-day panel uses the same permission-gated edit, status, and delete actions as List and Kanban. The form and dialogs preserve month, selected day, and filters. If the triggering action disappears after refresh, focus returns to the selected-day heading.

S4.13.5 Calendar passed controlled live acceptance. Authenticated Edge checks covered the global and project calendars at 1440, 1024, 768, 390 and 360 px across both themes, all three accents and both density settings. Month navigation, selected dates, task placement, filters, dialog dismissal and focus restoration were checked. An intentionally blocked month request showed an error and recovered through Retry.

The isolated MariaDB run verified 300 of 301 matching tasks at the cap, a failed page-two request that retained the first 100 tasks, and deduplication after a live offset shift. Calendar Create returned 201, date moves and clears and completion/reopening returned 200, and Delete returned an empty 204 and evicted detail. Active Calendar invalidation refreshed exactly the three loaded pages. The viewer received 403 for its own denied write and 404 for cross-tenant access, with writer task queries cleared at sign-out. List and Kanban retained page two when switching views. The disposable schema was removed after verifying fixture ownership.

### Task Detail Drawer

The global and project Tasks workspaces share one drawer across List, Kanban, and Calendar. It opens from the shared task action renderer and mounts the existing company/user/task-scoped detail query on demand. The drawer waits for a fresh matching response before rendering Overview. Project and relationship labels use permitted project-scoped lookups with ID fallbacks. Closing the drawer preserves the active view and its filters, pages, or calendar date. Shared modal focus handling returns to the opener, with the active Tasks view control as a fallback.

Checklist loads only on its tab after task details resolve. The company/user/task-scoped checklist cache refreshes after writes and reorder conflicts. The panel uses shared checkbox, inline form, and confirmation controls. Checklist completion counts are independent of task progress.

Comments load on their tab in server-ordered pages of 15. The drawer retains the selected page across tab switches. Page recovery requires a fresh successful response, and successful writes invalidate only the selected task's identity-scoped comment pages. Comment bodies render as plain text. Author labels reuse the current identity or cached authorized project-team data, with ID fallbacks.

Attachments use the same on-demand pagination and scope. Upload progress comes from Axios. Preview and download request private bytes with authenticated Axios outside the query cache, and cancel and release their transient resources when the task or tab unmounts.

Activity loads only on its tab and preserves the server's newest-first order. Task writes invalidate the affected identity-scoped activity pages. Successful task deletion removes the task detail and all four Drawer section caches for that identity and task. Checklist, comment, and attachment writes have no effect on Activity.

S4.14.7 acceptance is **PARTIAL**. Source review traced all six global and project List, Kanban, and Calendar entry points and reviewed the five panel contracts, authorization, request cancellation, pagination recovery, protected bytes, and modal behavior. An in-memory TanStack Query check reproduced retained checklist, comment, and attachment caches after task deletion. The corrected deletion callback removed all five task-specific caches and preserved the neighboring task and user caches. No authenticated browser session was available, so rendered entry points, keyboard and responsive coverage, and authenticated read-only checks remain pending. Live mutation, permission, and tenant-isolation acceptance await Drawer-specific authorization for the disposable environment. No schema or fixtures were created and no cleanup was required.

The authorized 2026-12-01 continuation superseded the initial PARTIAL result. Acceptance is **BLOCKED** on private-storage isolation. The HTTP worker used the normal private disk even though the CLI resolved the disposable root. Read-only reconciliation matched all 16 retained synthetic attachment records against files on the normal disk and found none on the disposable disk. The acceptance servers and browser were stopped. The disposable workspace directory and environment file were removed after connection and path checks. The isolated schema and attachment metadata were retained to identify the synthetic files.

Before the storage mismatch was discovered, the isolated authenticated browser reproduced a List opener focus failure after Escape. Restoring focus by task ID when the original action element is replaced fixed it. The browser retest opened and closed matching drawers and restored focus in all six global and project List, Kanban, and Calendar views. The viewer opened all five panels, retained the Comments page across tabs, and closed an image preview with Escape while the drawer remained open. The full viewport, theme, accent, and density matrix remains pending.

S4.14.7.5 resumed through the guarded acceptance launcher. Authenticated Edge exercised all five panels in 60 viewport, theme, accent, and density combinations. At 360 px the long title, comment, and filename remained contained, and at 390 px PageDown scrolled the hidden-scrollbar region. Browser checks covered nested preview Escape and blob URL revocation, List focus with retained search and missing-opener fallback, and the adjacent project and task views. The UI showed task Activity grow from 16 to 17 after Edit and to 18 after the status change without a reload. A browser task DELETE returned 204 and evicted the deleted task's detail and four section caches while retaining the neighboring task's cache.

Final S4.14.7 acceptance is **PASS**. Tenant B showed its own empty attachment panel after the tenant A logout, and no tenant A preview or attachment data appeared. After evidence was recorded, 19 remaining disposable files were verified and individually removed. The acceptance schema was dropped and confirmed absent. Disposable private storage and upload staging contained zero files. No files were written to normal private storage in the resumed run.

## Legacy boundary

Materials use lazy catalog and project-inventory routes. Their query keys include company/user identity plus project and inventory scope; Laravel ledger balances remain authoritative.


The old unrouted WowDash demo pages, layers, helpers, charts, duplicate services, and `MasterLayout` are preserved in `legacy-template/` outside `src`. Nothing in the maintained application imports that archive. It is excluded from active linting and bundling and can be inspected or selectively migrated later.

The maintained workspace shell uses a fixed desktop sidebar and top bar, a permission-filtered mobile bottom navigation, and an authorized Daily Report shortcut. Shell structure was adapted from the archived `MasterLayout` patterns, while its mock navigation, data, service layer, icon system, and theme implementation remain excluded. Shared shell sizing and colors are semantic theme tokens; page content remains feature-owned.

The company dashboard top section owns its heading, authorized project/period filters, and six-card KPI presentation under `src/features/dashboard`. Dashboard query keys include company, user, project, and period scope. Total and active project counts use server pagination metadata and are current snapshots; project scope applies to those counts. Period scope applies to Site Reports and the project-nested material-consumption summary. Unsupported labour attendance, client receivables, and contract-value metrics remain explicit unavailable states rather than client-derived estimates, and their cards follow the corresponding effective permissions.

## Verification boundary

The maintained Vitest command covers authentication, route authorization, platform company editing and administrator setup, company dashboard behavior, company profile permissions and refresh, users/roles/departments presentation authorization, profile/password flows, settings persistence, permission selection, and shared modal/form accessibility. Laravel feature tests remain the authoritative verification for tenant isolation and mutation authorization.

## Design Foundation — Phase 1: placement and Phase 1.1 review

SearchableSelect.jsx in src/components/ui owns the controlled combobox, keyboard handling and portal; AppUI.jsx re-exports it. modalScope.js supplies the shared modal context and stack used by AppModal and SearchableSelect. The top AppModal owns focus containment and Escape; its selects portal within the dialog subtree. Page menus use the lower page-dropdown layer and are dismissed when a modal opens. FilterBar owns its optional responsive grid layout. Projects list composes these shared primitives without a feature-local control system or new library. Existing native AppSelect remains available. Form integrations use Controller when adopting the controlled combobox.

index.html no longer loads legacy demo styles or Bootstrap; it retains Inter as an explicit font link. main.jsx imports tokens, theme definitions, then maintained component CSS. React Toastify retains its package stylesheet. Maintained CSS owns base box sizing, body typography, control inheritance and heading defaults. Archived components remain outside the runtime graph. Only Projects list gets page-specific composition changes in this phase. Visual rules belong in DESIGN_SYSTEM.md; preference logic is unchanged.

Phase 1.1 changes shared dropdown/modal integration and overflow containment only; Projects list remains the reference screen. No Dashboard or Project Detail layout restructuring is included. Source, automated and browser evidence are recorded separately in [DESIGN_FOUNDATION_VERIFICATION.md](../docs/DESIGN_FOUNDATION_VERIFICATION.md).

## Project client combobox

The shared ProjectForm uses Controller to connect ClientSelector to numeric-or-null client_id, including ref and blur for form focus/touched behavior. ClientSelector composes the existing SearchableSelect and useClientLookup; it supplies the selected client from project data and never marks selection dirty merely by fetching options. It debounces trimmed search by 250ms and disables secondary local filtering. Lookup query keys retain company/user identity plus search and bounded limit; React Query passes AbortSignal to the centralized Axios adapter so old requests cannot replace current query results. During debounce/refetch, stale options are hidden.

The existing lookup supports name/company search and a maximum limit of 50, with no pagination/cursor contract. Initial queries omit selected_id because that parameter alone restricts the response to the selected client. Current selection is supplied separately through selectedOption. This phase adds neither backend access nor a general clients.view requirement.

## Dashboard project progress preview

DashboardProgressOverview sits below the KPI grid and above Recent projects. Its separate useDashboardProgress query uses company/user/project-scoped dashboard keys with no period scope. All-project mode requests only page 1 with per_page=6, sort=created_at and direction=desc, and displays the returned total as a labelled preview. Selected-project mode uses the existing authorized project detail endpoint. Both read ProjectResource.progress_percentage directly, preserving zero and unavailable values. No chart pagination loop, aggregate inference, new endpoint or dependency is introduced; the existing project selector and KPI queries are unchanged. ApexCharts exists only in archived source and is absent from installed dependencies, so the chart uses feature-local HTML/CSS, adapting narrow rounded columns and dashed grid lines without legacy imports. Loading, empty, forbidden and request-error states precede chart rendering; full-name values are also available in a native details list.

## Dashboard financial summary availability

DashboardFinancialSummary is gated by effective expenses.view and sits beside Project Progress Overview when content width permits, otherwise below it. Current routes, controllers and resources expose no expense listing or complete category spending aggregate. ProjectResource.spent remains a literal placeholder and is never read by this widget. The card therefore renders only an unavailable message and explains that project/period filters do not apply. It performs no requests or financial calculations, creates no financial cache, and cannot display loading, zero or request-error states in the absence of a source. Identities without expenses.view receive no financial card. No accounting inclusion, currency conversion or category rules are inferred.

## Dashboard recent site photos

`DashboardRecentSitePhotos` uses `useSitePhotoCollection` to request the three most recent photos from `GET /site-photos`, ordered by photo date and ID descending. The request accepts optional project and date bounds, and the query key scopes results by company, user, and request parameters. Photo mutations invalidate this collection through the existing query keys. Each card uses its authorized project metadata for the detail link and requests a protected thumbnail with original-image fallback. The compact response omits approval and publication fields, so the widget leaves those statuses out.

View all opens the cross-project gallery in All projects mode and the project-specific gallery when a project is selected. The link carries the current project and applicable date bounds. Older photos are available through the gallery's server pagination.
## Dashboard site reports across projects

The existing DashboardTodaySiteReports.jsx module now renders Site Reports. It uses useDailyReportCollection and GET /daily-reports for both all-accessible-project and selected-project modes, with optional date_from/date_to from the dashboard period, four rows per server page and fixed report_date DESC/id DESC ordering. The standalone list supports all-project scope; dashboard View all carries project/period/date scope into the list while widget Previous/Next controls remain unchanged. Rows show a linked title, project, report date, optional creator, a compact existing summary excerpt and unchanged ReportStatusBadge; the title link uses each row's project ID.

Collection keys extend the existing daily-reports company/user root with collection and project/date/page parameters, so current mutations already invalidate them. AbortSignal reaches Axios. A keyed inner component resets pagination before new scope requests, including period changes; previous-data placeholders are not used. All time omits date filters and remains enabled without project selection. For bounded periods only, invalid/missing dates disable requests and show a valid-period prompt. Loading, empty, error and denied states remain distinct. The collection endpoint scopes report ownership and project access using TenantContext and Project.accessibleTo before counts, additionally retaining nested collection client visibility. It uses a compact preview resource and does not modify existing workflows or nested endpoints. Photos, protected images, charts, KPIs and lower dashboard sections are unchanged.

## Dashboard scope defaults and aligned widgets

Dashboard project and period state is local React state, with no saved filter restoration or auto-selection of the first project. New mounts default to empty project ID (All projects) and period=all (All time); deliberate live selections persist until the user changes them or the page unmounts. The existing This month/Custom controls remain. Material consumption accepts All time by omitting date filters from its existing selected-project summary; snapshot counts and unsupported KPI states are unchanged. Photos and reports share inclusive bounded-period scope and omit dates entirely for All time. Their selected project names may come from authorized selector data for scope text; individual item identification and navigation always use resource project metadata.

The shared dashboard-only row stretches two equal-width flex-column cards on desktop. The tallest content determines row height without fixed heights or JavaScript measurements; pagination uses auto top margins to sit at the bottom. The stacked mobile row retains natural independent heights. No standalone gallery/report layout, database record, schema or workflow is changed.

## Dashboard material stock status

DashboardMaterialStock sits below the completed Photos/Reports row and above Recent projects. useInventoryCollection and inventoryApi.collection consume the read-only GET /inventory collection with optional project_id and four rows per page. Keys extend the existing inventory company/user root with collection parameters, so existing inventory/material/document mutations invalidate the preview. AbortSignal reaches Axios and a keyed inner component resets pagination synchronously on project/identity changes. Dashboard periods are neither query keys nor parameters because current stock is a snapshot. Both All projects and selected-project modes retain project labels and project-scoped inventory navigation; View all is omitted for All projects because the inventory page is project-only. Effective inventory.view gates presentation and requests; the backend additionally enforces the existing client exclusion and project membership rules. No transaction-page sums, unit aggregation, record mutations or stock actions are introduced.

## Dashboard active projects

DashboardActiveProjects replaces the basic Recent/Your projects section without retaining a duplicate list. All-project mode requests GET /projects with status=active, per_page=5, page, sort=code and direction=asc; backend assignment/tenant/status restrictions precede pagination. Code is an existing supported ordering and normal active project codes are tenant-unique; the API exposes no secondary unique-ID sort parameter, so no unsupported tie-breaker is sent. Selected-project mode uses GET /projects/{id} because the list API has no exact project_id filter: the authorized single record is shown only for status=active, otherwise an explicit inactive-selection empty state is shown. No general paginated page is filtered locally.

useDashboardActiveProjects keys extend the projects company/user root with dashboard-active, project and page. Existing project mutations invalidate the root; optional AbortSignal now passes through the existing list/get adapters. Scope-keyed pagination resets synchronously, previous-data placeholders are absent, and dashboard periods are excluded. The shared DataTable has client search/sort/pagination disabled. ProjectStatusBadge and formatReportDate are reused; budgets follow existing project currency-formatting conventions and require projects.budget.view plus resource-authorized fields. No placeholder spending is consumed. View all is omitted because the standalone Projects page does not initialize an active filter from its URL. Read-only View links use the existing project detail route. Other widgets and Quick actions remain unchanged.

## Upcoming Milestones - Step 13 deferred

Source inspection found no maintained milestone/schedule model, migration, resource, endpoint, view permission, completion/status definition or navigation destination. No authoritative incomplete milestone collection exists to filter by a due-date window. Project expected_end_date/actual_end_date and ordinary work reports are not substituted for milestones. The legacy template also supplies no authoritative milestone capability.

Step 13 is deferred without adding a permanently unavailable card, scheduling schema, mock records, endpoint or dashboard request. Active Projects retains its existing full-width layout and current user edits. No 14-calendar-day window, timezone-boundary interpretation, urgency category or milestone status rule is implemented until an authoritative milestone capability defines those contracts. Existing widgets and Quick actions remain unchanged.

## Dashboard cleanup - Step 14

DashboardActiveProjects restores the previously commented server-pagination controls, resolving unused AppButton, setPage and meta lint failures. The existing five-row active-project request, server ordering, identity/project keys, cancellation and scope-reset behavior are unchanged. All-project results expose response-backed navigation/counts; selected-project mode hides pagination. CompanyDashboard adds a scoped composition wrapper and dashboardLayout.css for consistent section/header/footer spacing and compact permitted Quick actions, without modifying shared table/control behavior or existing widgets' data. Photos/Reports remain equal-height only at their desktop breakpoint; Financial Summary remains naturally compact. Milestones remain deferred. No backend, permission, API-contract or record changes are part of this cleanup.

## Daily Reports list integration - Step 16

DailyReportsPage now consumes useDailyReportCollection with submitted title search, status, optional project_id and date_from/date_to, and 15 rows per server page. Existing collection keys/cancellation and mutation invalidation are reused. Local title draft is distinct from the single committed search filter; changing another filter never submits unsubmitted text. Project/status/period/date changes and search submissions reset page. Explicit valid URL filters initialize the page, internal changes serialize them, and external URL/back-forward changes restore committed filters. Invalid live custom ranges show linked errors and disable requests; invalid explicit URL filter values use defaults. The list omits tables during denied/error states and handles an out-of-range page without impossible result ranges.

useReportProjectOptions owns only the remote project combobox lookup, using the existing project list search and detail adapters, identity-scoped project keys, 250ms debounce, AbortSignal and a bounded 50-row response with refine-search notice. Stale search options are hidden. projects.view gates lookup requests independently from daily_reports.view. Shared SearchableSelect and existing controls retain their focus/theme behavior.

The shared DataTable shows report title/summary, authorized project, report date, creator, stored worker total and ReportStatusBadge. Existing View/Edit/Delete rules and ConfirmDialog remain; URLs and deletion payloads use row.project.id, including All projects mode. Create remains permission/client-gated and may carry an explicitly selected project. Create/edit/detail pages and all other feature modules remain unchanged. Dashboard Site Reports View all is now available in both scopes and uses the shared report-list URL builder with current project/period/dates. Existing dashboard verification limitations remain outstanding.

## Create Daily Report - Step 17

DailyReportForm adds an opt-in sectioned presentation used only by CreateDailyReportPage. DailyReportCreateSections composes shared SectionCards and existing registered fields inside that same form. The default branch, EditDailyReportPage, initialization, update label/destination and legacy workforce markup are retained. Create removes its obsolete first-100-project wrapper request and uses ReportProjectField with the existing useReportProjectOptions server search, identity-scoped queries, cancellation, debounce, bounded results and refine-search notice. A URL-fixed project remains fixed and registered; its authorized label can load independently without clearing the field. No first project is selected automatically and report_date remains blank by default.

WorkersPresentField's opt-in sectioned branch uses Controller for enum-backed searchable categories and useWatch to disable categories currently used by other rows. Existing category values, useFieldArray IDs/add/remove behavior, append defaults (first unused category with explicit zero after Add category), numeric registration and server distinct-category rules remain unchanged. Initial workers remain empty. The Edit branch retains its existing native category selector and visual layout; its data/submission behavior is unchanged. No derived worker total or additional payload field is submitted.

The existing dailyReportSchema/reportPayload, project-nested create call, client exclusion/route permission, pending handling, success toast/detail destination, cancellation destination and server-error mapping remain intact. Save Report is still the operation label. Failed saves retain entered values because no form reset/remount is introduced. There was no unsaved-change prompt in the original form, and none is added. No backend, list/detail page, schema, workflow or dependency changes occur in this phase.

## Linked client workflow and unified directory

ClientsPage now composes one typed server-backed ClientDirectory; account/contact tabs are removed. The read-only directory includes business Clients and explicitly account-only client-role Users only where users.view authorizes account data. Row type determines routes/actions, so user IDs never enter Client CRUD. No business Client is fabricated or inferred by matching email/name. The existing role-user read endpoint remains compatible but is no longer the directory presentation. The unused separate-account component/hook were removed.

ClientForm uses contact-only clientSchema for editing and createClientSchema for new linked creation. Create adds the shared-section login email/password/confirmation fields and accessible per-field visibility controls through ClientAccountFields. ClientLoginAccountDialog mounts only for a deliberately chosen unlinked contact; clientLoginSchema validates its prefilled name/email and new credentials. Both forms retain non-sensitive values on failure, clear password fields after failed submissions, keep credentials in transient form/request memory only and guard duplicate submissions with a synchronous ref plus shared busy buttons. No browser persistence is used.

useClientAccountOptions exposes the backend role/permission/schema decision; the UI does not assume clients.create alone permits user provisioning. Both new and existing-contact actions enforce the exact respective client permission plus users.create, roles.assign and the server role-grant ceiling. The Add Client entry remains available to actors with the required base provisioning permissions. Its combined form stays visible during deployment/role availability failures, with a disabled fieldset and disabled save action, plus a precise reason. Credentials cannot be entered until creation is available; Cancel remains usable. Existing-contact actions remain visible but disabled when deployment is unavailable. Contact email edits remain independent of login email. Client details and directory show authoritative linked state and users.view-gated safe account metadata.

useClientDirectory includes company/user/filter/page identity under the company/users invalidation prefix, accepts AbortSignal, and does not use previous-scope placeholders. Existing Users mutations therefore invalidate account status in this directory. useClientMutation invalidates the clients root (including detail/options/project lookup), company/users, projects and dashboard roots. Contact/detail/options keys retain company/user scope; contact list/detail and unified-directory keys also distinguish users.view capability so a permission change does not reuse account-bearing rows. The UI explicitly gates account metadata as well. Submitted search, server ordering/counts/pagination, separate error/empty states and contained table scrolling are preserved.

The backend ClientService follows existing user creation defaults, hashing, team-scoped role assignment and safe audit conventions; the existing UserAccountService handles revocation/deletion rather than creation and is not repurposed. The unique nullable clients.user_id relationship is prepared in a migration; the connected database records it as applied (read-only recheck on 2026-11-17). Deployments missing it must apply it before provisioning. See ../docs/CLIENT_ACCOUNT_PROVISIONING.md for implementation files, transaction boundaries, read-only versus isolated runtime evidence and remaining limits.

### Clients directory presentation-only refinement

ClientsPage, ClientDirectory and directory-scoped additions in clients.css compose the existing PageHeader, SectionCard, AppInput, FilterBar, DataTable, badges and actions. The separate Entry type column is folded into Client/Account cells. Account-only rows still route solely to Users; business-client actions, confirmation/link dialog, permission predicates and backend availability gating are preserved. Server search remains explicitly submitted with page reset, and sorting/counts/pagination/recovery remain server-owned. No provisioning, API, query-hook, schema, relationship or grant changes are part of this refinement.

Provisioning availability keys also distinguish the base create/update/user-create/role-assign permissions. Successful combined creation redirects to Client detail only with clients.view; otherwise it returns to authorized Users or the dashboard. Contact updates return the same users.view-gated account metadata as contact reads.
