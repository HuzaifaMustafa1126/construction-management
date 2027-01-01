# S6 Workforce business rules

Approved S6.1 contract unless marked proposed or pending. See [access controls](S6_WORKFORCE_ARCHITECTURE.md), [database design](S6_DATABASE_SCHEMA.md) and [implementation plan](S6_IMPLEMENTATION_PLAN.md).

## Register and trade

Each worker belongs to exactly one company. Require a nonblank name and controlled trade. No application account, automatic login or user link. Phone, CNIC, joining date and default daily rate are optional. A supplied rate must be nonnegative. Zero is valid and different from unknown. Support active/inactive status, soft deletion and authorized restoration. Preserve prior assignments and attendance.

Trim surrounding whitespace, convert blank to null and accept only 13 ASCII digits or the standard 5-7-1 hyphenated form. Reject malformed values before stripping hyphens. Preserve leading zeroes. Enforce company uniqueness by keyed digest including soft-deleted workers. Multiple nulls and reuse across companies are allowed. Handle concurrent collisions safely. Offer authorized restoration after identity confirmation. Never automatically restore or reveal a restricted record.

| Stable trade | UI label | Proposed S5 projection |
|---|---|---|
| mason | Mason | mason |
| helper | Helper | helper |
| electrician | Electrician | electrician |
| plumber | Plumber | plumber |
| carpenter | Carpenter | carpenter |
| painter | Painter | painter |
| steel_fixer | Steel Fixer | steel_fixer |
| operator | Operator | operator |
| welder | Welder | other |
| supervisor | Supervisor | other |
| other | Other | other |

Use the existing [S5 type list](../backend/app/Models/DailySiteReportWorker.php) as the destination contract. Verify exact tokens against the installed checkpoint at integration. Show original Welder, Supervisor and Other counts separately before combining into one Other row. Unknown values must surface for resolution. No silent omission.

## Project assignment

Require same-company project and active, non-deleted worker. Reject inaccessible and archived projects. Start is mandatory. End is nullable and inclusive, and cannot precede start. A default rate is a suggestion only. Require explicit confirmation of the nonnegative project rate, even when zero. Preserve the confirmed rate independently of default changes.

Serialize by worker and recheck inside a transaction. Two intervals on the same project overlap if each starts on or before the other's end, treating null as open-ended. Closing on Monday allows a return starting Tuesday. Different projects may overlap. Preserve ended assignments and their attendance. Proposed rate changes close one period and start a new non-overlapping period. Reject changes invalidating recorded dates. No rewriting a past rate through a generic edit.

## Project-day attendance

Use the tenant company's timezone for calendar dates and future-date checks. The company migration supplies Asia/Karachi by default and Laravel app time is UTC. Read the configured company value, never a fixed offset or browser clock. No project override was identified. Block writes on missing/invalid zones pending configuration. Store audit instants in UTC. For any future project override, retain one company-wide definition of a worker-day.

Require authorized project access, assignment covering the date, matching company and worker, and date no later than business today. Reject duplicate worker-days even across projects, including absence and leave. Never move a mark implicitly. Unmarked is missing data, never a fifth stored value. Proposed default is to block fresh marks for inactive/deleted workers pending historical eligibility policy. Allow authorized corrections to existing history independently of current eligibility.

| Code | Status | S5 physical headcount | Time rules |
|---|---|---:|---|
| P | present | 1 | Optional times and explicit overtime |
| A | absent | 0 | Both times null and overtime zero |
| H | half_day | 1 | Optional times and explicit overtime |
| L | leave | 0 | Both times null and overtime zero |
| Unmarked | No row | Unknown | No assumed absence or hours |

Half-day weighting is separate from headcount. Overtime is a nonnegative decimal entered explicitly, default zero. No inferred overtime, payroll or payment calculations. Remarks are optional up to 255 characters.

**Proposed validation pending approval.** Accept valid local clock times only. Preserve incomplete times explicitly with an incomplete indicator and derive no duration. Hold ambiguous reversed or equal pairs for resolution until overnight and zero-length policy is approved. An approved overnight design may need an end-day offset or dated instants. Do not infer midnight rollover. Validate decimal precision and storage range separately from any business maximum. No invented hour caps, rounding, breaks, shift lengths or correction windows. Revalidate the complete resulting state on correction. Require explicit removal of worked times and overtime when changing to A/L.

## Bulk save and correction protocol (proposed mechanism)

1. Load an authorized project/date roster with assignment IDs and an opaque version covering eligible rows and current marks. Exclude sensitive fields from the public version. Show unmarked and already recorded elsewhere safely. Mark-all-present is an explicit UI action with a visible scope, never an automatic default.
2. Accept one request for the entire day. Validate shape, repeated worker IDs, statuses, dates and permission. Omitted/unmarked workers stay unchanged. No partial save or deletion by omission.
3. Within one transaction recheck company, project, authorization and roster. Lock participating worker rows in ascending ID order, then applicable assignments and worker-days in deterministic order. Use the same lock order for assignment changes, lifecycle transitions and corrections. Recheck across authorized company records even when the other project is hidden.
4. Compare expected versions under lock. Return an unchanged result for an identical authorized retry. Reject stale divergent writes, missing expected rows and other-project collisions as safe 409 conflicts. Return row validation issues as 422. A marked row cannot be changed via normal marking. Preserve the unique worker-day constraint as the final race barrier. Roll back the entire batch on any failure, including audit failure. Never use blind upsert or last-write-wins.
5. Set original marker from authenticated user, capture the applicable assignment, trade and rate, and persist authorized events atomically. Acknowledge only after commit. On conflict reload and reconcile before resubmission. No foreign-project names, IDs or actors in an inaccessible collision.
6. Require independent correction authorization, current version and nonblank reason. Lock and preserve original marker, assignment, snapshots and worker-day identity. Append actor, UTC instant, reason, old and new editable values in the same transaction. No hard deletion. A wrong-project/day entry needs an approved exceptional correction policy.

## Historical reads and reporting

Use frozen trade and project rate for recorded days. Resolve historical assignment and worker including deleted records under company scope. Late marking after a trade change cannot recover the earlier trade from a current record. Require effective history or reviewed historical evidence before claiming the snapshot. Never silently substitute a new rate or trade.

Offer daily totals, individual history, project/trade filters, inclusive date ranges and monthly sheets. Use explicit local first day through the next month's exclusive start for monthly queries. Return P/A/H/L counts independently, summed exact overtime and unmarked only for known eligible roster dates. Exclude future days from incompleteness. Do not double-count a marked worker-day across projects. Distinguish another-site conflict from an unmarked opportunity without naming hidden projects. Historical unmarked counts need dated eligibility evidence. Where unavailable report unknown coverage. No payroll totals.

CSV and native XLSX are both required. Authorize every export using the same scoped query and field allowlist as the summary. Show reporting boundaries and timezone. Stream CSV via PHP fputcsv with explicit delimiter, enclosure and escape policy. For untrusted text detect leading controls, whitespace and formula triggers (=, +, -, @, tabs and line breaks), neutralize dangerous cells before quoting, and double embedded quotes. Write XLSX strings as explicit text, never formulas, hyperlinks or macros. Keep numeric totals typed. Verify exported files with spreadsheet readers, Unicode, malicious inputs, month transitions and restricted users. Evaluate OpenSpout for streamed XLSX or PhpSpreadsheet for richer formatting after checking PHP, extensions, memory and package compatibility. No package selection or installation in S6.1.

## Optional S5 prefill contract

Only an authorized editor of a draft or changes_required report with attendance access may preview or refresh for the same company, project and report date. Keep manual entry available. Read eligible roster and attendance, aggregate snapshot trades by the physical counts above, show original trade breakdown, unmarked/incomplete warnings, differences and any existing hours affected. Distinguish missing data from a confirmed zero.

Require explicit apply and replacement confirmation, including for empty results. Recheck report editability, date, permissions and attendance freshness at save. Supply only distinct S5 trade counts through the existing report workflow. Never invent hours or retain incompatible manual hours silently. Preserve unknown man-hours semantics. Once saved the report is an independent snapshot. Attendance edits never push into reports. Submitted and approved reports stay protected. Retain S5 client projection, review, publication and branded PDF behavior. No individual workforce identity, rates or remarks flow into report disclosures.

## Decisions still open
Before activation approve custody and rotation for protected identity data, field-level grants, role rollout, unassigned lookup, Other mapping, historical evidence for late entry, effective eligibility, rate transitions, incomplete and overnight times, hour limits, backdating, exceptional reversal, retention and spreadsheet dependency.
Also approve missing timezone behavior, period closure and exceptional reversal authority. No implicit grants or unapproved business limits.

## S6.2 historical controls

S6.2 approved actor retention: a user referenced by worker_attendance.marked_by, worker_attendance_revisions.original_marked_by or worker_attendance_revisions.corrected_by cannot be permanently deleted while referenced. Deactivate the account to revoke access. Preserve the original identities and return the existing HTTP 409 with full transaction rollback on blocked deletion. Existing rules still govern all other accounts. No cascade, nulling, reassignment or substitute accounts.

Attendance captures the verified assignment, trade and confirmed rate for that day and starts at lock_version 1. Keep the original marker and both snapshots immutable. The dedicated revision records correction actor, UTC instant, version, mandatory reason and protected before/after fields. Do not copy identity, contact data or rates into revision JSON. Do not put free text or serialized workforce models into activity logs. S6.6 must authorize and atomically compare/increment the version, append the revision, and establish dated evidence before late entries. Current trade, rate or eligibility alone is insufficient.

S6.2 reserves encrypted storage and a per-company keyed digest. Operational CNIC writes are blocked pending S6.4. Check duplicate digests including soft-deleted records and use authorized restoration. See [key lifecycle](S6_DATABASE_SCHEMA.md#protected-identity).
