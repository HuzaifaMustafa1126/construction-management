# S5 Backend Final Audit

See the [S5 final acceptance report](S5_FINAL_ACCEPTANCE_REPORT.md) for consolidated verification and the outstanding browser and deployment gates.

## Baseline and evidence

The audit started on clean `main` at `7bd155f5fde21460489d5643c7886630dfe7da26` (`Production PDF Renderer and Protected Download Endpoint`). Local `origin/main` was even with `main` at the start. The repository contains 50 migrations, matching the previously accepted applied testing baseline of 50. This source review did not reconnect to a database to recount applied migrations.

| Accepted S5.8.7 evidence | Passed | Failed | Assertions |
| --- | ---: | ---: | ---: |
| Targeted SQLite | 202 | 0 | 4,745 |
| Full backend SQLite | 351 | 5 known | 5,665 |
| MariaDB integration | 103 | 0 | 1,381 |

The MariaDB evidence included 93 observed lock waits. These are historical verification results for the baseline checkpoint. S5.9.1 reused them during the source audit.

## Backend feature inventory

| Phase | Implemented at the checkpoint |
| --- | --- |
| S5.1–S5.3 | Tenant-scoped report and photo endpoints, protected originals, report-date conflict protection, locked workflow changes, bounded batch uploads with compensating file cleanup, and audit logging. |
| S5.4 | Structured report activities and material usage snapshots, workforce hours and calculated man-hours, temperature, safety notes and visitor notes. Report material usage leaves inventory untouched. |
| S5.5 | Submission validation, authorization before date conflict checks, report review and resubmission, protected allowlisted review history, and separate publication. |
| S5.6 | Rejected photo metadata correction and explicit resubmission, preserved original and review audit evidence, and MariaDB concurrency coverage. |
| S5.7 | Private derivative records, bounded GD processing, after-commit dispatch, protected delivery with original fallback, and bounded backfill, pending recovery and reconciliation commands. Processing defaults off. |
| S5.8 | Protected PDF route, scoped report data, branded A4 template, bounded private photo embedding, isolated render process, download limits and stale-snapshot handling. Runtime verification and production activation default off. |

Report workflow writes lock and check their current state inside transactions. Report aggregates and workflow audit writes participate in those transactions. Photo mutations similarly use row locks, and explicit resubmission retains the original file and prior rejection event while clearing the live review fields. Upload storage is external to the database transaction and needs compensating cleanup. Publication is a Boolean separate from workflow status for both resources.

The route, permission, response and client integration details are in the [frontend API contract](S5_FRONTEND_API_CONTRACT.md). The review used the [routes](../backend/routes/api.php), controllers, policies, request validators, resources and runtime configuration as the source of truth. Context came from the [backend README](../backend/README.md), [RBAC compatibility report](STEP_2_RBAC_PERMISSION_COMPATIBILITY_REPORT.md), [Daily Reports](FRONTEND_PHASE_3_2_DAILY_REPORTS.md), [Site Photos](FRONTEND_PHASE_3_3_SITE_PHOTOS.md), [frontend architecture](../frontend/FRONTEND_ARCHITECTURE.md) and [design system](../frontend/DESIGN_SYSTEM.md).

## Findings at S5.9.1

| Severity | Finding | Consequence and disposition |
| --- | --- | --- |
| High | With both `client` and `company_admin`, report detail authorization takes the administrator branch before the client visibility check. Project access and cross-project scopes also let that role combination bypass assignment. | A mixed-role actor with the required read permission can retrieve draft or unpublished report content by ID within the company and can see published records for unassigned projects. The report-associated photo endpoint shares the parent-report authorization; its child query still limits client output to approved, published photos. Project photo listing, metadata and protected image delivery also inherit the administrator assignment bypass for published photos. PDF authorization explicitly requires actual assignment and publication for actors with the client role. |
| High | Mixed-role management eligibility disagrees across policies. Report update, submit, publication and deletion can accept a mixed-role administrator with the corresponding grants and an eligible state. Photo review, visibility and deletion use administrator policy checks without a client exclusion, and these mutations bypass the read-visibility check. | The client boundary depends on the endpoint. Report creation and review and photo creation, update and resubmission already reject client-role actors. Resolve precedence at the backend and cover read, binary and write paths with explicit mixed-role tests. |
| Medium | The existing React report review dialog initializes publication on, offers the checkbox to every eligible reviewer, and sends the value on approval. | An authorized administrator can publish unintentionally. Reviewers without publication authority can get a 403 on an otherwise valid approval. Reset to off on every opening, gate the control to reviewers with publication authority, and omit the field for everyone else in the frontend workflow step. |

The mixed-role conclusions are source-confirmed and depend on the effective role combination and action grants. No live accounts or tenants were probed. [Report policy](../backend/app/Policies/DailySiteReportPolicy.php), [photo policy](../backend/app/Policies/SitePhotoPolicy.php), [project scope](../backend/app/Models/Project.php), [photo controller](../backend/app/Http/Controllers/Api/SitePhotoController.php), [report review UI](../frontend/src/features/daily-reports/pages/DailyReportDetailsPage.jsx).

At the S5.9.1 checkpoint, the client REST report included issues, delay details, general notes and submission attribution that the client PDF omitted. S5.9.2 adopts the PDF disclosure rules for REST. Treat omitted activity references as permission-sensitive fields when building edits. Serializing an absent reference as null can clear an existing binding or snapshot. The current basic form does not yet submit these structured fields.

## Unrelated known failures

| Debt | Accepted failure | Separate owner area |
| --- | --- | --- |
| TECH-001 | Department supervisor scenario returns 403 instead of 200. | Department supervisor access |
| TECH-002 | Inventory reporting scenario returns 403 instead of 200. | Inventory reporting authorization |
| TECH-003 | Project inventory scenario returns 403 instead of 200. | Project inventory authorization |
| TECH-004 | Stock adjustment scenario returns 403 instead of 201. | Stock adjustment authorization |
| TECH-005 | Platform company creation fixture omits `admin.password` and returns 422 instead of 201. | Platform company test fixture |

## Deferred deployment acceptance

- Keep `DAILY_REPORT_PDF_ENABLED` and `DAILY_REPORT_PDF_RUNTIME_VERIFIED` off. S5.8.6 remains deferred. Close the two previously reproduced synthetic workspace-integrity findings before activation. A workspace manifest changed after snapshot creation could still be served, and a pre-existing output hardlink could be overwritten. Qualify workspace identity and ownership, exclusive file creation and artifact integrity through delivery with the production service account and filesystem.
- Qualify child-process supervision and termination under timeout and cancellation, native memory and aggregate host pressure, workspace quotas and cleanup, concurrent same-actor and cross-actor load, private storage isolation, and deployment-specific PHP binary and extensions. Confirm the shared lock semantics across the intended worker topology, HTTP and proxy limits, monitoring, and rollback. Local route and harness evidence does not establish these production properties.
- Revisit the accepted dependency-advisory report, which previously recorded 83 advisories in its audit scope. Re-run the dependency review at deployment qualification and evaluate the actual deployed dependency set. Urdu and Arabic RTL shaping and typography require separate PDF acceptance.
- For photo processing, verify the derivative migration, private storage access, CLI PHP with GD JPEG/PNG/WebP, EXIF and Fileinfo, DB queue and supervised worker, retries, and operational logging. Verify Windows timeout and process handling without PCNTL or qualify the target Linux runtime. Run recovery, reconciliation and historical backfill only through a separately approved deployment operation. The frontend can use protected original fallback while processing is disabled.
- Upload cleanup compensates for failures inside the owned transaction. A successful upload in an enclosing transaction that later rolls back can leave its attempt-owned original. Carry this limitation into storage operations and avoid using the upload workflow inside a broader transaction until cleanup ownership is resolved.

## S5.9.2 implementation

The client role takes precedence for both features. Client reads require a current company project assignment and an approved, published record. This applies to collections before pagination, project lists, detail, report-associated photos and all protected image variants. PDF eligibility uses the same assignment check. Client users cannot manage either feature or read report history. Existing internal permissions, creator/uploader rules and administrator access continue to apply to internal users.

Client REST report responses follow the client PDF disclosure rules. They omit issues, delay details, general internal notes and creator, submission and review attribution alongside the existing internal-only sections. Client project list rows include temperature. The compact directory retains its summary and pagination and omits creator for clients.

The targeted regression ran in isolated SQLite memory with temporary storage and GD enabled. All 204 tests passed with 4,800 assertions, zero failures and zero skips. The runs covered 70 report, 55 photo, 24 PDF and 55 project, tenant and permission tests. PHP syntax, Pint and whitespace checks passed for the S5.9.2 files. The existing frontend edit has trailing whitespace at line 35 of `TaskActionDialog.jsx`.

The frontend approval dialog still needs to default publication off and offer combined approval and publication only to reviewers with publication authority. PDF activation remains gated on deferred deployment acceptance.

## S5.9.3 final acceptance

Source review and regression verification used `c47db7dffa09d266f593c390ca483cc5d6a0189a` (`Final Backend Integration Corrections`). This existing checkpoint contains the S5.9.2 implementation, tests and documents as well as the pre-existing frontend edit. It was retained as committed.

| Verification | Newly observed result |
| --- | --- |
| Targeted SQLite | 204 executed, 203 passed, 1 PDF assertion failure, 4,736 assertions and zero skips on the initial run. The failed test passed on an isolated rerun with 79 assertions and also passed during the full suite. The historical clean S5.9.2 run was 204 passed with 4,800 assertions. |
| Full SQLite | 358 executed, 353 passed, five known failures and zero skips, 5,720 assertions. All failures matched TECH-001 through TECH-005. |
| MariaDB 10.4.32 | Guard verified the authorized testing schema and all 50 migrations. Across the passing groups, 103 cases and 1,381 assertions passed. The first materials run timed out waiting for `binding-before-soft-delete`. The independent materials rerun passed 13 cases and 121 assertions and confirmed retained fixture hashes. |
| Code quality | PHP syntax, Pint, S5 whitespace and documentation links passed. The pre-existing frontend line 35 whitespace finding remains documented. |

The intermittent PDF failure occurred while looking for internal narrative text in the rendered output. It did not recur in either subsequent verification of the test. Keep this result distinct from the five known full-suite failures and from PDF production qualification.

SQLite ran in memory using isolated temporary storage and compiled views. MariaDB used only `construction_management_s5_testing` with disposable regression fixtures and temporary storage. The runner preserved existing fixtures, and performed no schema creation, reset or migration. Development and production data, persistent application images and configuration files were outside the verification runs.

Accept the existing S5 backend checkpoint for frontend integration. The current React screens and dashboard can consume the documented APIs and extend their existing workflows. The deferred deployment requirements above continue to govern production activation.
