# S6 Workforce implementation plan

S6.1 recorded the [architecture](S6_WORKFORCE_ARCHITECTURE.md), [business rules](S6_BUSINESS_RULES.md) and [schema](S6_DATABASE_SCHEMA.md). S6.2 passed SQLite verification. S6.2.1 passed on the reconstructed isolated MariaDB database only. The next implementation step requires separate approval.

## Sequence and acceptance

| Step | Dependencies | Scope and deliverables | Acceptance evidence |
|---|---|---|---|
| S6.1 Audit and architecture finalization | S0–S5 checkpoint and reviewed audit | Baseline, domain contracts, access design, schema options, roadmap | Four linked documents distinguish approved rules from pending choices. Clean application baseline preserved |
| S6.2 Database foundation, models and relationships | Approved S6.2 scope and actor retention | Five migrations, four models, three enums and targeted inverse relationships | Verified on isolated SQLite and reconstructed MariaDB in S6.2.1 |
| S6.3 Workforce permissions and tenant security | S6.2 and reviewed access matrix | Scoped policies, field projections, capability discovery, default-role delta and existing-company rollout plan | Supervisor marking works in approved defaults. Customized roles preserved. Missing tenant, client, unrelated project and cross-company reads/writes denied |
| S6.4 Workers management backend APIs | S6.2–3 and identity format | Directory, trade/project filters, pagination, create, edit, status, soft deletion and restore | No login. Optional fields round-trip. Concurrent normalized duplicates rejected within company including deleted workers. Same identifier allowed across companies. Sensitive responses verified |
| S6.5 Project worker assignment backend APIs | S6.4 and project membership | Dated roster, selector, explicit rates, close and return operations | Inclusive boundaries, concurrent overlap, inactive/archived denial, different-project overlap and preserved historical rates verified |
| S6.6 Bulk attendance and correction backend APIs | S6.5, approved time and revision policy | Roster versions, atomic day save, snapshots, conflicts and reasoned corrections | One bad row rolls back all. Identical retry is safe. Competing project inserts and stale corrections cannot overwrite history. Actor and revision retained in real MariaDB races |
| S6.7 Attendance summary and monthly export APIs | S6.6, approved export capability and library | Daily totals, worker history, project/trade/date filtering, monthly sheet, CSV and native XLSX | Reconcile counts and overtime with source marks including missing days and month ends. Verify spreadsheet safety, field restrictions and project boundaries in both formats |
| S6.8 Workers management frontend | S6.3–4 | Lazy page, sidebar, responsive directory, drawer, filters, activation and restoration | Correct permission controls, server pagination, masked fields, identity cache reset, validation and accessible feedback |
| S6.9 Project Labour tab and assignment frontend | S6.5 and S6.8 | Project tab, scoped worker lookup, confirmed rates, periods and closure | Team access remains separate. Unauthorized options hidden. Reassignment, overlapping dates and confirmation covered |
| S6.10 Mobile-friendly attendance marking frontend | S6.6 and S6.9 | Date roster, P/A/H/L tap controls, explicit mark all present, exceptions, time entry, save and conflict review | No implicit absence or hidden overwrites. One bulk save. Time a supervisor marking 40 workers on mobile in under two minutes |
| S6.11 Attendance history, summaries and export frontend | S6.7 and S6.10 | Monthly history, date/project/trade filters, correction interface, dashboard and authenticated downloads | Filter scope matches exported sheet. Pending/error states, redacted UI, filename handling and cleanup verified |
| S6.12 S5 Daily Site Report integration | S6.6–7, S6.10–11 and approved mapping | Authorized preview, differences, warning, explicit apply and refresh for editable reports | P/H each count one. Unmarked stays unknown. Manual data protected, no fabricated hours, frozen published reports and unchanged client/PDF disclosure |
| S6.13 Integration verification and UI refinement | S6.2–12 | Isolated Laravel and MariaDB regression, frontend checks, authenticated role/browser QA, responsive review and timing evidence | Cross-tenant IDs, stale tabs, simultaneous saves, correction rollback, lifecycle, CSV/XLSX, mobile timing and S0–S5 regressions evaluated against recorded baseline |
| S6.14 Final acceptance and Git checkpoint | S6.13 evidence and explicit checkpoint authority | Acceptance report, limitations, exact diff review and approved Git checkpoint | All final gates met or exceptions explicitly recorded. Verify SHA, files, tracking and status. Push or release requires separate authority |

## S6.2 implementation and verification report

Baseline: main at cf378a819fe1c07151ebee606c2e9c29fd0837e6. Initial changes were the four untracked S6 documents. Compared the first 51 sorted migration filenames with git ls-tree HEAD exactly. No earlier file changed. The S6.1 live audit remains the development reference. No live connection was used for S6.2.

### Exact inventory

The following is the complete repository order by basename. Items 1–51 were retained. Items 52–56 are additive. Repository inventory is distinct from applied database history.

1. `0001_01_01_000000_create_users_table`
2. `0001_01_01_000001_create_cache_table`
3. `0001_01_01_000002_create_jobs_table`
4. `2026_10_12_073240_create_personal_access_tokens_table`
5. `2026_10_12_075713_add_role_to_users_table`
6. `2026_10_12_111226_add_profile_fields_to_users_table`
7. `2026_10_13_000000_add_status_to_users_table`
8. `2026_10_13_072725_add_department_to_users_table`
9. `2026_10_16_112853_create_permission_tables`
10. `2026_10_16_112855_create_activity_log_table`
11. `2026_10_16_112856_add_event_column_to_activity_log_table`
12. `2026_10_16_112857_add_batch_uuid_column_to_activity_log_table`
13. `2026_10_16_120000_create_companies_table`
14. `2026_10_16_120100_add_company_id_to_users_table`
15. `2026_10_18_140000_add_deleted_at_to_users_table`
16. `2026_10_18_150000_add_profile_fields_to_companies_table`
17. `2026_10_18_150100_create_departments_table`
18. `2026_10_18_150200_add_department_id_to_users_table`
19. `2026_10_18_160000_create_projects_table`
20. `2026_10_18_160100_create_project_user_table`
21. `2026_10_19_090000_create_daily_site_reports_table`
22. `2026_10_19_090100_create_daily_site_report_workers_table`
23. `2026_10_20_090000_create_site_photos_table`
24. `2026_10_20_100000_create_material_catalog_tables`
25. `2026_10_21_090000_create_project_inventory_tables`
26. `2026_10_21_100000_create_material_receiving_tables`
27. `2026_10_24_100000_create_material_consumption_tables`
28. `2026_10_24_110000_create_material_stock_adjustment_tables`
29. `2026_10_24_120000_add_saas_onboarding_to_companies_table`
30. `2026_10_27_000000_add_platform_admin_to_users_table`
31. `2026_10_28_120000_add_s7_material_requests_and_transfers`
32. `2026_10_29_120000_make_user_attribution_nullable_for_permanent_deletion`
33. `2026_10_30_120000_create_staff_invitations_tables`
34. `2026_10_30_130000_fix_staff_invitations_expires_at_definition`
35. `2026_11_03_090000_create_clients_table`
36. `2026_11_03_091000_add_client_id_to_projects_table`
37. `2026_11_03_092000_register_client_permissions`
38. `2026_11_03_100000_create_project_code_counters_table`
39. `2026_11_03_101000_register_project_restore_permission`
40. `2026_11_13_120000_add_user_id_to_clients_table`
41. `2026_11_18_120000_create_project_phases_table`
42. `2026_11_18_130000_create_milestones_table`
43. `2026_11_18_140000_create_tasks_table`
44. `2026_11_18_150000_create_task_checklist_items_table`
45. `2026_11_18_150100_create_task_comments_table`
46. `2026_11_19_090000_create_attachments_table`
47. `2026_12_10_090000_add_structured_fields_to_daily_site_reports`
48. `2026_12_10_090100_create_daily_site_report_activities_table`
49. `2026_12_10_090200_create_daily_site_report_materials_table`
50. `2026_12_16_090000_create_site_photo_derivatives_table`
51. `2026_12_29_090000_create_company_document_settings_table`
52. `2026_12_30_090000_add_workforce_tenant_parent_indexes`
53. `2026_12_30_090100_create_workers_table`
54. `2026_12_30_090200_create_project_workers_table`
55. `2026_12_30_090300_create_worker_attendance_table`
56. `2026_12_30_090400_create_worker_attendance_revisions_table`

### Implementation and evidence

Four App/Models classes use BelongsToCompany. Company exposes four inverse collections, Project exposes assignments and marks, and User exposes marks plus both revision roles. WorkerTrade, WorkerStatus and AttendanceStatus are backed enums with UI labels. Company identity, actors and snapshots are protected against unsafe filling. Hidden fields and revision allowlists are defense in depth. Field policies and explicit resources remain required. No changes to user deletion code, roles, S5, controllers, endpoints or frontend.

Verification used inline PHP in separate isolated SQLite :memory: processes. Before applying any migration, checked testing environment, shared read/write PDO, empty main file path, foreign key enforcement and SQLite activity logging. Compared the 51-migration source inventory with Git. Applied all 56 up definitions in order. Reviewed keys and indexes, checked foreign_key_check, reversed only the five additions in memory, then reapplied them. No persistent tests or fixtures. Sessions used synthetic database-backed records for revocation checks. The Laravel kernel and the existing controller/service were exercised directly. No HTTP server or external database was required.

| Area | Result | Evidence |
|---|---|---|
| Schema and models | PASS | Foreign key consistency, tenant tuples, cast and relationship round trips, guarded fields, snapshot preservation after rate/trade edits and worker deletion, scoped reads and ownership rejection |
| Worker and assignment | PASS | Same-company digest duplicate including trashed rejected, multiple nulls and cross-company digest accepted, malformed pair and invalid status/trade/rate rejected, later assignment permitted, reversed period denied |
| Attendance | PASS | Cross-project duplicate day, mismatched assignment, invalid company and actors, invalid status, absence/leave time violations, negative amounts and zero version rejected. Original actor and snapshots protected |
| Revisions | PASS | Wrong company, foreign actor, incorrect original marker, invalid JSON, duplicate version and blank reason rejected. Instance update/delete denied. Restricted serialization and protected revision fields checked |
| Account deletion | PASS | Synthetic authenticated Laravel HTTP requests returned 409 separately for original marker and correction-only user. Compared every table before and after both failures after warming the admin token and freezing the clock to isolate normal last-used writes. Included access tokens, password-reset rows, project attribution, membership, grants, sessions and history. Independent unreferenced account deletion succeeded |
| Inactive accounts | PASS | Both status requests succeeded. Database sessions and tokens revoked, old token and password access denied, historical identities intact |
| Engine qualification | PASS | SQLite evidence above. See S6.2.1 below for native MariaDB evidence |

### S6.2.1 isolated MariaDB verification report

**PASS for the reconstructed test baseline.** The previous testing database had been dropped. No matching authorized backup was found in the checked project, XAMPP backup, Downloads or temporary locations. No restore was attempted. Earlier records, old run IDs and historical auto-increment positions are unavailable for comparison. This is a new synthetic baseline.

**Identity and authority.** Verified a server-only TCP connection with no default database at 127.0.0.1:3306, MariaDB 10.4.32, server ID 1 and XAMPP data directory C:/xampp/mysql/data. Confirmed absence by exact schema metadata before creating only construction_management_s5_testing (utf8mb4, utf8mb4_unicode_ci). Reconnected independently and confirmed zero tables, schema name, collation, server, port and data path. Laravel testing connections resolved to the same reader/writer identity with the isolated activity logger, cache, sessions and private storage. No development connection, copied data, restored dump, password reset, permission rollout or server configuration change.

#### Reconstruction checkpoints

| Checkpoint | Migrations | Tables | Evidence |
|---|---:|---:|---|
| New isolated database | 0 | 0 | Verified independently before creating migration history |
| Batch 1 | 51 | 52 | The first 51 names in the ordered list above matched HEAD. The sorted repository list matched the reviewed plan. Laravel Migrator used explicit absolute paths. All tables InnoDB. Checked 128 FK columns for orphaned records |
| Test catalog | 51 | 52 | The two registration migrations left five catalog entries. CompanyRolesPermissionsSeeder completed the 106-name test catalog required by syncPermissions while the company, user, role and grant tables were empty. No default business seeding. No historic tenant fixtures available |
| Batch 2 | 56 | 56 | Only items 52–56, in order. Parent indexes followed by workers, assignments, attendance and revisions. All five succeeded. Verified exact names by ID and sorted order, batches 51 + 5, InnoDB, 153 FK columns, no orphans or cross-schema links |

The fresh 52-table baseline differs from the prior audit's 50-table count. Stopped after the batch to inspect the history and table set. All 51 files had succeeded. Every table was explained by first-batch definitions, configured package tables or the migration ledger. No migration was repeated. The existing runner's original guard compared 51 applied names with the entire checkout. Its startup printed 50. With 56 files present the maintained suite was reserved for the complete inventory. The six maintained scenario groups create their own tenants and dependent fixtures.

**Baseline table inventory (52):** `activity_log`, `attachments`, `cache`, `cache_locks`, `clients`, `companies`, `company_document_settings`, `daily_site_report_activities`, `daily_site_report_materials`, `daily_site_report_workers`, `daily_site_reports`, `departments`, `failed_jobs`, `inventory_transactions`, `inventory_transfers`, `job_batches`, `jobs`, `material_categories`, `material_consumption_items`, `material_consumptions`, `material_deliveries`, `material_delivery_items`, `material_request_items`, `material_requests`, `material_stock_adjustment_items`, `material_stock_adjustments`, `materials`, `measurement_units`, `migrations`, `milestones`, `model_has_permissions`, `model_has_roles`, `password_reset_tokens`, `permissions`, `personal_access_tokens`, `project_code_counters`, `project_inventories`, `project_phases`, `project_user`, `projects`, `role_has_permissions`, `roles`, `sessions`, `site_photo_derivatives`, `site_photos`, `staff_invitation_roles`, `staff_invitations`, `suppliers`, `task_checklist_items`, `task_comments`, `tasks`, `users`.

**Recovery and preservation.** Source checkpoint cf378a819fe1c07151ebee606c2e9c29fd0837e6 plus the separately listed S6 files, ordered filenames, batch boundaries and fresh catalog initialization describe reconstruction. The original test data cannot be recovered from this evidence. Before batch 2, SHA-256 of the sorted row-hash inventory was `52494702969b0a65e23bea7c2287a0371bbbd1ede7da67c1dc93d96449d09353`. The same fingerprint matched after S6 using the first 51 migration rows. It matched again after native fixture cleanup. All original migration record IDs, names and batches and all 106 catalog rows were preserved. The other 50 baseline tables were initially empty, including companies, projects, users, reports, materials and inventory. The suite then added its own synthetic records. Full hashes across all rows naturally change when those records are added. Compared the original records independently after the suite and used the runner's own retained-fixture checks between groups. InnoDB sequence counters can advance on attempted or rolled-back inserts.

#### Native checks

See [MariaDB table definitions and keys](S6_DATABASE_SCHEMA.md#s621-native-mariadb-inspection). Foreign key, unique and check enforcement were enabled. Reviewed all 51 new column definitions including unsigned IDs, nullability, decimal scales, defaults and the 13 restrictive references with ordered child and parent keys. The four tables have 5, 2, 6 and 4 checks respectively.

| Area | Status | Observed behavior |
|---|---|---|
| Domain and precision | PASS | Valid four statuses, confirmed inclusive end date, default overtime 0.00 and lock version 1. Decimal 9999999999.99 and overtime 1.25 round-tripped. Invalid worker and attendance statuses, unsupported trade, blank name, reversed period, negative rates/snapshot/overtime and zero versions failed. Absent and leave each rejected either clock and nonzero overtime |
| Tenant relationships | PASS | Valid same-company creation succeeded. Mismatched worker, project, assignment tuple, marker, original actor, correcting user, platform actor without company and invalid attendance parent failed. Also rejected a different original marker within one company. Native FK error 1452 |
| Uniqueness and identity | PASS | Same and different-project duplicate worker-days and repeated revision versions returned 1062. Multiple null lookups and cross-company reuse succeeded. Live and soft-deleted same-company duplicate digests failed. Missing or short digest rejected. Synthetic 2,460-byte opaque text round-tripped. Default projections excluded protected attributes. No real identity, operational encryption, keys or rate calculations |
| History | PASS | Closed assignment and soft-deleted worker remained resolvable after changing current rate and trade. Historical values persisted. Invalid previous and updated JSON, blank reason and invalid versions rejected. Instance updates to identity and snapshots and instance revision update/delete were blocked. Model events can be bypassed by raw SQL and bulk writes |
| Account lifecycle | PASS | Authenticated Laravel kernel calls in an outer rollback transaction returned HTTP 409 separately for the original marker and correction-only user. Frozen time and a warmed admin token isolated ordinary last-use metadata. Full before/after table serialization matched for each rejected deletion. Direct restrictive deletion returned 1451. Eligible unreferenced deletion succeeded. Deactivation removed database sessions and tokens, denied prior token and password login, and preserved original and correcting actors. No cascaded history loss |
| Contention | PASS | Independent connections 275 and 276 attempted the same worker/day on distinct projects. Observed the waiter linked to the winner in INNODB_LOCK_WAITS. Winner committed. Waiter received 1062 and rolled back its separate valid row as well. Exactly one winning mark remained before targeted cleanup |
| Fixture comparison | PASS | Most probes ran in outer rollback transactions. The race required committed parents visible to both connections. The first cleanup comparison ran before commit on a separate connection, so cleanup rolled back. Verified the exact random synthetic tenant and owned IDs before scoped cleanup and confirmed the original hash from a fresh read. All four S6 tables finished empty |

#### Runner and retained evidence

Updated only [Bootstrap.php](../backend/tests/Integration/MariaDb/Bootstrap.php) and [run.php](../backend/tests/Integration/MariaDb/run.php) in the maintained suite. The guard requires exactly 56 files, SHA-256 `e37bf941b645848013ab70a2e0c06e6017540d74ad2f569440db45d0c6a27a8e` for the sorted extensionless basenames separated by LF without a trailing newline, exact ordered database equality and InnoDB. Kept original server, schema, opt-in, logging, storage, queue, connection and fixture restrictions. Startup reports 56. PHP lint and targeted Pint passed.

| Maintained group | Cases | Assertions |
|---|---:|---:|
| workflow | 36 | 468 |
| activities | 9 | 80 |
| materials | 13 | 121 |
| workforce | 8 | 108 |
| aggregate | 13 | 155 |
| derivatives | 24 | 449 |
| **All, exit 0** | **103** | **1,381** |

The maintained S5 suite ran once in all mode. Its workforce group covers S5 report aggregates. S6-specific checks used inline synthetic verification separately. The maintained groups retained these nonempty tables after execution. All other tables had zero rows. Counts include disposable synthetic role bindings only within the isolated testing schema.

`activity_log` (157), `companies` (8), `daily_site_reports` (67), `daily_site_report_activities` (21), `daily_site_report_materials` (23), `daily_site_report_workers` (43), `inventory_transactions` (1), `materials` (17), `material_categories` (3), `measurement_units` (8), `migrations` (56), `model_has_roles` (15), `permissions` (106), `projects` (8), `project_inventories` (1), `project_phases` (10), `project_user` (6), `roles` (13), `role_has_permissions` (810), `site_photos` (49), `tasks` (8), `users` (16).

All-table row fingerprint after the suite: `c85993c8507ef2a870c2cca527cf139c763cdc5e3cbcc005db160f8fa12d3a7b`. A second read after the final rolled-back checks matched. The scoped hash excludes sequence counters and describes this reconstruction only.

**Remaining work.** The worker-day index supplies the final duplicate barrier. S6.6 must still implement roster version matching, competing corrections, atomically paired revision history, late-entry evidence and stale-write handling. S6.4 owns key management and CNIC lifecycle. MariaDB checks cannot prove project eligibility, non-overlapping assignments, exact historical inputs, clock policy or authorization. This verifies the maintained database suite and targeted foundation probes only. The complete S0–S5 application, browser and production acceptance matrices were outside this run. No development deployment, commit or S6.3 work was authorized.

### S6.2.2B current development backup and integrity review

**PASS for file verification. PARTIAL for historical preservation and integrity.** This is a current-state recovery point taken after batch 15. It cannot establish the prior contents, execution date or operator of that batch. S6.2.2A found the five migrations already recorded. No reliable immediately preceding snapshot or matching restore evidence was located. A new backup cannot replace that missing evidence.

#### Read-only baseline

- main at cf378a819fe1c07151ebee606c2e9c29fd0837e6 with five tracked modifications, 16 untracked files and an empty index. The first 51 migration paths and five approved additions are in the ordered inventory above. The development ledger agreed exactly with the repository, plan and pinned inventory. Zero pending. Entries 52 through 56 are batch 15.
- Local XAMPP MariaDB 10.4.32, loopback port 3306 and C:/xampp/mysql/data. Verified construction_management independently of construction_management_s5_testing with distinct read-only connections. Counts in every development table matched S6.2.2A. Total 1,549 rows in 56 InnoDB tables, including 56 migration rows. There were 23 populated tables. All four S6 tables were empty. The separate testing ledger contained the 56 expected names. The testing database was excluded from the dump.

Count reconciliation used read-only transactions and per-table counts. The complete reference inventory is below. Zero-count tables are included. No record values are shown.

| Development table | Rows | Development table | Rows |
|---|---:|---|---:|
| activity_log | 111 | migrations | 56 |
| attachments | 0 | milestones | 0 |
| cache | 9 | model_has_permissions | 0 |
| cache_locks | 0 | model_has_roles | 13 |
| clients | 2 | password_reset_tokens | 3 |
| companies | 4 | permissions | 112 |
| company_document_settings | 1 | personal_access_tokens | 73 |
| daily_site_report_activities | 0 | project_code_counters | 4 |
| daily_site_report_materials | 0 | project_inventories | 0 |
| daily_site_report_workers | 1 | project_phases | 0 |
| daily_site_reports | 5 | project_user | 2 |
| departments | 0 | project_workers | 0 |
| failed_jobs | 0 | projects | 2 |
| inventory_transactions | 0 | role_has_permissions | 1084 |
| inventory_transfers | 0 | roles | 36 |
| job_batches | 0 | sessions | 5 |
| jobs | 0 | site_photo_derivatives | 0 |
| material_categories | 0 | site_photos | 3 |
| material_consumption_items | 0 | staff_invitation_roles | 0 |
| material_consumptions | 0 | staff_invitations | 0 |
| material_deliveries | 0 | suppliers | 0 |
| material_delivery_items | 0 | task_checklist_items | 2 |
| material_request_items | 0 | task_comments | 0 |
| material_requests | 0 | tasks | 2 |
| material_stock_adjustment_items | 0 | users | 10 |
| material_stock_adjustments | 0 | worker_attendance | 0 |
| materials | 0 | worker_attendance_revisions | 0 |
| measurement_units | 9 | workers | 0 |

The 261 tenant checks completed with five missing-user pivots and zero incomplete checks. All 141 declared FK joins and 97 same-company comparisons remained clean. Current counts agree with S6.2.2A. This reconciliation tests physical presence and business references as of review time. The reconstruction inventory above identifies the 52 legacy tables. Development differed from the testing baseline in row contents. The isolated synthetic data cannot serve as development preservation evidence.

#### Current logical backup

| Evidence | Verified value |
|---|---|
| Local file | `%LOCALAPPDATA%\ConstructionERP-Private-20270101T112046Z-9fb20212\construction_management_S6_2_2B_current_20270101T112121Z.sql` under the developer's local Windows profile |
| Created / completed in UTC | 2027-01-01T11:21:21Z / 2027-01-01T11:21:22Z from the local filesystem clock |
| Size | 270,956 bytes |
| File SHA-256 | `2ad68838c8d2321a96b2fe2c672337f861e72d2e2f99ede7c9a1a9bf2671b48c` |
| Utility | XAMPP C:/xampp/mysql/bin/mysqldump.exe, 10.19 distribution 10.4.32-MariaDB Win64. Exit 0, no diagnostic output |
| Scope | Exactly construction_management, schema and data, indexes, constraints and migration history. Triggers, routines and events enabled. Zero such objects and zero views were present at inspection |
| Consistency | All InnoDB. No other connection using the development schema at the precheck. The utility held a global read lock for the dump via --lock-all-tables to exclude concurrent writes and DDL. Temporary server-wide write blocking ends with the utility. No XAMPP reconfiguration |
| Storage | Local fixed NTFS volume outside Git and XAMPP. New directory protected against inherited access. Only the developer's Windows account and SYSTEM have full access. File inherits only those two entries. Owner checked, both paths checked for reparse points. Plain SQL protected by filesystem ACLs. No separate backup encryption or off-device copy claimed |

Used explicit loopback TCP and schema selection, no client defaults, UTF-8 (utf8mb4), quick reads, binary-safe dumping and one insert per row. No drop-table, drop-database, restore-time table locks or key disabling requested. Credentials were passed privately to the child process. No credentials, SQL data or backup files belong in Git. The backup contains sensitive data and needs the same protection as the source.

**File verification PASS.** Nonempty, one expected database declaration and selection, all 56 complete definitions, all 56 per-table counts, 1,549 parsed data rows, all 56 original migration tuples and one completion footer. No unexpected destructive statements. One staff invitation expiry default was expressed in UTC by the dump. The source session was five hours ahead of UTC. All 56 definitions matched SHOW CREATE TABLE after normalizing that instant. Sorted, transient row comparisons matched every value after timestamp normalization. No row values or per-record fingerprints were printed. PHP and Windows independently verified the same SHA-256.

**Restore evidence MISSING.** No import, scratch schema, service stoppage or application write test. Database-only scope excludes upload bytes, private attachments, encryption keys, secrets and server-level users or grants. File verification does not prove recoverability or preservation before S6. Maintain secure access to the backup and any separate file/key recovery materials. Check storage policy and retention before relying on a single local copy.

#### Restore procedure requiring separate approval

1. Obtain explicit restore authority, a maintenance window and an approved clean, disposable MariaDB instance with no access to development, production or the retained testing schema. The dump carries its original database declaration and USE directive. Selecting a different default database in a client cannot redirect it safely.
2. Verify the private path, access list, byte length and SHA-256 independently with Get-FileHash. Abort on mismatch. Before any live recovery, first protect the then-current state. Confirm the target host, port, data directory, version, InnoDB, time zone support and absence of a conflicting schema independently.
3. Use the compatible MariaDB command-line client over TCP on the authorized recovery instance with an interactive password prompt and utf8mb4. Import the reviewed file using the client's source command with a local path using forward slashes, or binary-safe standard input redirection from cmd.exe. Preserve the dump's UTC prologue, charset and session restoration directives. Do not use continue-on-error. Avoid PowerShell text transcoding. Stop on any diagnostic and inspect partial DDL before considering a retry.
4. Check completion, 56 applied names and batches, 56 tables, 1,549 rows and exact per-table counts. Compare normalized schema metadata, live-source fingerprints where available, parent references and the known exceptions below. Verify any separately approved assets and application compatibility before release. Retain restricted evidence. A successful restore test remains a separate decision.

#### Existing integrity findings

All joins used physical parent tables, including soft-deleted users. The assessment never retrieved bearer material, credential digests, names, addresses, contact details, free-text log properties or remarks for display. Scope labels below refer to missing subjects only.

**Role assignments — PARTIAL.** Five of 13 model_has_roles rows have no physical User. All five match the exact company/model/role triples in the [Step 4 tenant report, section F](STEP_4_TENANT_INTEGRITY_PREFLIGHT_REPORT.md#f-violations-and-bounded-identifier-samples). All are App\Models\User, web guard, on the same active, non-deleted company team with matching roles.company_id. All four role definitions still exist. Deletion events also corroborate the team. No direct user permission assignments. No grant was changed.

| Scope in prior report order | Role assignments | Orphan access records | Owner evidence |
|---|---|---:|---|
| U1 | project_manager, quantity_surveyor, store_keeper | 1 | Legacy user.deleted |
| U2 | site_supervisor | 1 | Legacy user.deleted |
| U3 | site_supervisor | 0 | Legacy user.deleted |
| U4 | None | 10 | Sole missing access owner outside those three. No corresponding user-subject event found. Company and deletion mechanism unverified |

Spatie scopes grants by company team. Neither a pivot nor a role proves the user still exists. Keep these five assignments out of S6.3 effective-user counts. Reused subject keys or careless synchronization could attach stale privileges. Scope permissions to live eligible users and reviewed roles within each company. Preserve the eight valid assignments, customized grants, direct permissions, definitions and team context. A role rollout cannot resolve these orphaned links.

**Sanctum — PARTIAL.** 12 of 73 personal_access_tokens rows refer to three physically missing App\Models\User parents. All 61 others resolve to physically present, non-trashed users. This says nothing about whether those 61 credentials are active. All 12 orphans lack a per-record expiry, have creation and update times older than 30 days, and exceed the effective 480-minute creation-age rule. Five have no recorded use. Seven have historical last-use metadata, all older than 30 days. Two records overlap the legacy role owners. Ten relate to U4. A last-use timestamp cannot establish who used a credential or whether access succeeded after deletion.

The installed Laravel Sanctum Guard checks configured age, record expiry, provider and tokenable support. Normal Laravel user resolution also applies SoftDeletes. Account middleware checks current account and company eligibility. The current [user service](../backend/app/Services/UserAccountService.php) revokes access on deactivation or permanent removal, including database sessions where applicable. It clears the role and direct permission pivots transactionally on permanent removal. The [controller](../backend/app/Http/Controllers/Api/UserController.php) writes user.permanently_deleted inside that transaction. Historical code preceding 4f5bbea logged user.deleted and called ordinary deletion on a SoftDeletes model. This supports earlier lifecycle activity but cannot establish how individual rows became physically missing. Treat the 12 as stale orphaned credential records. No secret fields were selected for the orphan review. No authentication attempt, pruning or revocation took place. No scheduled Sanctum prune was found in the inspected application routes or code. External schedules remain unknown.

**Activity history — preserve all 111 entries.** Every actor resolves to an existing, non-trashed User. Of 111 subjects, 85 resolve physically and 26 lack a current row across eight original subjects. Counts below use registered model types and event codes only. No payloads were copied.

| Missing subjects | Events | Evidence and disposition |
|---|---|---|
| Five users, 18 events | user.created 5, user.deleted 3, user.permanently_deleted 2, user.role_assigned 3, user.role_removed 1, user.status_changed 2, department.user_unassigned 2 | All five have creation and subsequent deletion history. All 18 entries have a matching deletion event at or after that entry. The two explicit permanent deletions have no residual assignments or access records. The three legacy events do not prove physical removal |
| Two daily reports, 6 events | site_report.created 2, site_report.submitted 2, site_report.approved 1, site_report.deleted 1 | Four events for one subject have deletion corroboration. Two events for the other have none. Current report deletion is soft. Investigate physical absence separately |
| One staff invitation, 2 events | staff_invitation.created 1, staff_invitation.cancelled 1 | Current cancellation updates the invitation and clears pending fields. Cancellation alone cannot explain physical absence |

Retained events may be valid historical evidence independent of current parent existence. Deletion is corroborated for 22 events, with four lacking a matching deletion record. The application config sets 365 days for activity cleanup and excludes soft-deleted subjects from automatic resolution. Physical checks included trashed rows. No retention intent can be inferred solely from an unresolved relationship. Preserve the logs, review available history and retention policy with the owner, and avoid deleting, rewriting, relinking or manufacturing subjects.

#### Separate proposed remediation only — approval required

Scope controls below fingerprint ordered numeric row keys only. No credential values, stored credential digests or personal fields enter the manifests. For each scope, use exact binary User discriminator, a physical users anti-join on the global primary key including trashed rows, unsigned decimal key components separated by a colon, rows joined by LF with no final newline. Generate SHA-256 over the ordered key list. Bind the approved role or token request to its own scope, count and reviewed owners. Never treat a count alone as approval.

- **R (five rows).** Use only the five company_id:model_id:role_id tuples in Step 4 section F sorted numerically in that order. Recheck the roles, web guard, team, historical markers and role names in the table above. Selection fingerprint `f538fdfd131f4db2ccd37928f2685be5e5e718f065bc53055859133f0c7f0cc9`. No removal of role definitions, role permissions, direct grants, unrelated pivots or valid users.
- **T (twelve rows).** Use only personal_access_tokens.id:tokenable_id pairs from the missing-User population, numerically ordered by row primary key. Selection fingerprint `3999752e4cfbedd1603fe57d8e5d053db5d97193df11fa87f30fe66671339aec`. Require the U1/U2/U4 distribution of 1/1/10, the same absent parents and stale metadata. Obtain explicit owner review for U4. Exclude every existing parent regardless of company, status, soft deletion or apparent expiry. Do not run broad pruning or revoke all credentials for any user.

1. Obtain separate, explicit approval for each set and confirm the intended deletions with the owner. Recheck database and Git identity, clock policy and the private backup checksum. Make and verify a separately authorized fresh backup immediately before any change if state has moved. Require reviewed recovery steps and a protected preimage kept outside Git. Keep any sensitive recovery data within approved private storage.
2. Quiesce identity, restore, token-issuance and role-sync activity. Run separate short InnoDB transactions for R and T. Under repeatable read lock missing parent primary-key gaps and target rows in stable order. Test gap protection beforehand. Recheck the exact immutable allowlist, missing parents with unscoped reads, ownership evidence and counts under lock. Abort on changed type, restored parent, altered lifecycle metadata, unknown team or concurrency uncertainty.
3. Only after approval, restrict the proposed change to those reviewed primary/composite keys with the same physical-missing-parent condition. Expect exactly five or twelve as applicable. Compare unaffected row fingerprints, role definitions, role grants, active credentials, tenants and all audit references in the transaction. Roll back the whole set on any discrepancy. Never extend scope to new orphans.
4. After each approved commit, independently repeat the tenant preflight and polymorphic checks. At this baseline expect eight user-role pivots and 61 access rows after both approved actions. Each residual orphan count should be zero. Preserve all 111 historical log rows and confirm unchanged resolved-user assignments and credentials. Record evidence and separately arrange normal authorized permission-cache handling if needed.
5. Prefer rollback before commit. A later reversal requires separate approval, an isolated restore of the verified backup for comparison, and a reviewed recovery of only the affected rows. Never overwrite unrelated newer changes. Recheck ownership and key reuse. Reinserting credentials or grants can restore access. Require explicit security review and prefer reissuance under normal account controls when appropriate.

#### Acceptance boundary

Preserve development utf8mb4_general_ci and the isolated utf8mb4_unicode_ci default. The four development Workforce table defaults and ten inherited text columns differ. Both JSON columns remain utf8mb4_bin. International name comparisons and ordering can differ, while canonical lowercase hexadecimal lookups and numeric tenant references keep the same intended behavior. Revisit explicit search comparison and tie-breaking in S6.4 only. No normalization authorized.

The verified current logical backup closes the current-state file requirement. No reliable immediately pre-S6 snapshot, historical restore evidence or independent restoration drill was established. Those limitations remain. The five assignments predate this phase and warrant a decision before permission synchronization. Seek separate owner disposition of the two cleanup scopes and preserve the historical log. S6.2 structural acceptance can be recorded with these exceptions after review. No data repair, Git checkpoint or S6.3 authorization follows from this assessment.

## Decision gates

- S6.2 selected parent indexes plus dedicated revisions. Further schema work requires separate approval. S6.2.1 acceptance covers the isolated test database only.
- Before S6.3 approve field access, directory discovery, correction/export capabilities and reviewed company-specific rollout. Do not change grants during planning.
- Before S6.6 settle late-entry eligibility, historical trade evidence, overnight/incomplete times, maximum hours, correction period, exceptional reversal and audit retention. Before S6.7 approve dependency compatibility, historical coverage and monthly sheet fields. Before S6.12 confirm the Other projection and stale-preview behavior.

## Final acceptance and exclusions

Require secure registration, individually confirmed project rates, preserved trade/rate/actor history, one mark per worker-day, atomic daily save and auditable corrections. Time from a loaded roster to confirmed successful save on a mobile device, including exceptions. Record device, network, roster mix and elapsed time. Require 40 workers in under 120 seconds. Verify monthly CSV and XLSX, optional S5 count prefill, tenant and project isolation and existing S0–S5 behavior. Preserve separately documented S5 browser and production qualifications.

Exclude payroll, salaries, deductions, advances, attendance payments, biometrics, GPS, worker portal, native applications, accounting integration and S7 or later work. S6.3 needs explicit approval. No commit or push authorized.
