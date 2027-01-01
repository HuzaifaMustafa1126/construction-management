# S6 Workforce database specification

S6.2 foundation with S6.2.1 isolated acceptance. See [architecture](S6_WORKFORCE_ARCHITECTURE.md), [business rules](S6_BUSINESS_RULES.md) and [phase gates](S6_IMPLEMENTATION_PLAN.md).

The Build Plan p.24 defines the three core tables. Approved S6.2 enhancements include protected CNIC storage, company-qualified parent indexes and references, assignment linkage, frozen trade and rate, concurrency version, actor retention and a separate revision table. The five repository migrations are authoritative. Isolated SQLite acceptance is recorded in the [implementation report](S6_IMPLEMENTATION_PLAN.md). S6.2.1 verified the reconstructed isolated MariaDB schema. No development deployment was performed.

## Shared definitions

For each table include id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, company_id BIGINT UNSIGNED NOT NULL REFERENCES companies(id), created_at and updated_at DATETIME NOT NULL supplied by Laravel in UTC. All IDs below are BIGINT UNSIGNED. All fields are NOT NULL without defaults unless explicitly nullable (DEFAULT NULL), generated or assigned a default below. On MariaDB use InnoDB with database-default character set and collation. Use short secondary index names. All FKs use ON DELETE RESTRICT and ON UPDATE RESTRICT. No cascading historical deletion. Index each FK unless covered by a leading key below. Use a single canonical trade definition from [rules](S6_BUSINESS_RULES.md).

## workers

| Column | SQL definition |
|---|---|
| name | VARCHAR(200) |
| phone | VARCHAR(50) NULL |
| cnic_encrypted, cnic_lookup_digest | TEXT NULL and CHAR(64) NULL. Both null or both supplied with nonempty ciphertext and 64-character digest |
| trade | VARCHAR(100), controlled 11 values |
| daily_rate | DECIMAL(12,2) NULL |
| joining_date | DATE NULL |
| status | VARCHAR(16) CHECK active/inactive, explicitly supplied |
| deleted_at | TIMESTAMP(0) NULL |

Unique (company_id,cnic_lookup_digest) including deleted rows, unique (company_id,id). Index (company_id,status,trade) and (company_id,name). Require a nonblank name, valid trade and nonnegative optional rate. Deleted workers retain their identity reservation.

Worker uses BelongsToCompany and SoftDeletes. It belongs to Company and has many ProjectWorker assignments and WorkerAttendance records. There is no account link. See [key lifecycle](#protected-identity).

## project_workers

| Column | SQL definition |
|---|---|
| project_id | BIGINT UNSIGNED FK projects(company_id,id) with company_id |
| worker_id | BIGINT UNSIGNED |
| start_date | DATE |
| end_date | DATE NULL, open ended |
| daily_rate | DECIMAL(12,2), explicitly confirmed |

FK (company_id,worker_id) references workers(company_id,id). Unique (company_id,project_id,worker_id,id) provides the assignment target. Index (company_id,project_id,start_date,end_date), (company_id,worker_id,project_id,start_date,end_date). Check daily_rate >= 0 and end_date IS NULL or end_date >= start_date. No permanent unique project/worker pair. Range overlap requires serialized checks including open ends and equal boundaries. Preserve closed rows and protect dates with existing marks.

ProjectWorker belongs to Company, Project and Worker. It has many WorkerAttendance records via project_worker_id. Project and Worker have many assignments. Prefer explicit assignment models for multiple periods. Preserve rates by closing and reopening periods. Never detach an entire roster on edit.

## worker_attendance

| Column | SQL definition |
|---|---|
| project_id | BIGINT UNSIGNED FK projects(id) |
| worker_id | BIGINT UNSIGNED |
| attendance_date | DATE, company calendar day |
| status | VARCHAR(16) CHECK present/absent/half_day/leave, explicitly required |
| check_in, check_out | Each TIME(0) NULL |
| overtime_hours | DECIMAL(5,2) DEFAULT 0.00 |
| remarks | VARCHAR(255) NULL |
| marked_by | BIGINT UNSIGNED FK users(company_id,id) with company_id, immutable original actor |
| project_worker_id | BIGINT UNSIGNED, assignment reference |
| trade_snapshot | VARCHAR(100), controlled historical trade |
| daily_rate_snapshot | DECIMAL(12,2), confirmed assignment rate at that date |
| lock_version | INT UNSIGNED DEFAULT 1, optimistic concurrency counter |

**Unique (worker_id,attendance_date)** across every project. Worker IDs are globally unique. Do not add project_id to that key. No attendance soft-delete or hard-delete workflow. Unique (company_id,id) and unique (company_id,id,marked_by) for revision linkage. FK (company_id,worker_id) to workers(company_id,id) and FK (company_id,project_id,worker_id,project_worker_id) to project_workers(company_id,project_id,worker_id,id). Index both child tuples, project_worker_id and (company_id,marked_by). Reporting indexes (company_id,project_id,attendance_date,worker_id) and (company_id,attendance_date,worker_id). Review actual query plans before adding trade indexes.

Require nonnegative overtime and snapshot rate, positive version and null clocks plus zero overtime for absent/leave. Limit clock values to valid local wall times. Do not add a business shift cap. Use server validation for business today, approved shift semantics and interval coverage. Capture snapshots server-side, never recalculate from current worker fields. Keep marker identity even after staff access ends. The approved retention policy applies.

WorkerAttendance explicitly maps worker_attendance. It belongs to Company, Project, Worker, ProjectWorker and the original User. It has many revisions. The original actor, tenant, project, assignment, worker-day and snapshots are protected on instance update. Historical worker, project and actor relationships include soft-deleted records. Use the tenant scope for every lookup.

## Approved worker_attendance_revisions

**worker_attendance_revisions** uses shared IDs, company and timestamps above. Add worker_attendance_id BIGINT UNSIGNED, original_marked_by BIGINT UNSIGNED, corrected_by BIGINT UNSIGNED, corrected_at DATETIME(6) UTC, reason TEXT, previous_values JSON, updated_values JSON and version INT UNSIGNED, all required. FK (company_id,worker_attendance_id,original_marked_by) references worker_attendance(company_id,id,marked_by). Both actor IDs reference users(id) restrictively. Unique (worker_attendance_id,version). Index (company_id,worker_attendance_id,corrected_at), (company_id,original_marked_by) and (company_id,corrected_by). Append once per successful correction, with version matching the new row version. No updates or deletes. Both timestamps record insertion. Restrict free text and exclude identifiers such as CNIC, contact fields and rates from payloads. Record old and new status, clocks, overtime and protected remarks only. Authorize revision disclosure separately.

WorkerAttendanceRevision belongs to Company, WorkerAttendance, the original marker and the correcting User. Restrict both edits and deletes via model events. S6.6 must enforce authorized atomic writes, increment the version and create the corresponding revision. The database rejects duplicate attendance/version pairs but does not enforce append-only behavior against direct SQL.

## Tenant and engine strategy

Both existing parents have additive unique (company_id,id) keys. Child project and actor FKs always pair company_id with the referenced ID. Workers and assignments use the same company-qualified strategy. Company IDs themselves reference companies(id). The assignment tuple enforces matching company, project and worker. Correction provenance also matches the attendance marker. All references restrict deletion. No existing parent columns or rows are rewritten.
- S6.2 approved actor retention: a user referenced by worker_attendance.marked_by, worker_attendance_revisions.original_marked_by or worker_attendance_revisions.corrected_by cannot be permanently deleted while referenced. Deactivate the account to revoke access. Preserve the original identities and return the existing HTTP 409 with full transaction rollback on blocked deletion. Existing rules still govern all other accounts. No cascade, nulling, reassignment or substitute accounts.
- MariaDB target: InnoDB with unsigned bigint IDs, checked VARCHAR domains and validated JSON. Verify actual index selection, restrictive references, strict decimal and wall-time behavior, collation, JSON checks and competing writes on the authorized server. See the isolated acceptance evidence below.
- SQLite uses INTEGER primary keys, validated JSON text and inline checks. Enable foreign keys for every connection. SQLite cannot certify MariaDB locking, collation, unsigned ranges or decimal precision. Require Laravel validation of lengths, precision, canonical enum case, valid dates and local times, assignment coverage, eligibility, actor authority, snapshots and concurrent versions.

## Model and storage boundaries

Assignment identity, start and confirmed rate are immutable on model update. Only the end date can close the period. S6.5 must serialize overlap checks and preserve attendance dates. S6.6 must verify date coverage, eligibility, version, historical evidence and the confirmed trade and rate before saving. Assignment keys establish ownership and tuple consistency only. Eligibility dates and actual snapshot values require application evidence.

Revision reason must be nonblank. Model creation permits only scalar or null values keyed by status, check_in, check_out, overtime_hours and remarks in the before/after JSON. Redact sensitive text in S6.6 before saving. Keep correction times in UTC. DB checks enforce JSON syntax, identity, actor and version uniqueness. Model events are bypassable by direct SQL or bulk queries. No claim of physical immutability.

## Protected identity

Store ciphertext only in cnic_encrypted. Reserve a 64-character hex digest using HMAC-SHA-256 with a tenant-specific lookup key over normalized digits. Never store raw CNIC or an unkeyed digest. Both columns remain null when absent. No secrets or active crypto service are introduced. Eloquent blocks changed identity attributes until S6.4. Direct SQL and bulk writes bypass model events.

Before S6.4 enablement, approve separate encryption and lookup keys held outside source and logs, securely provisioned and scoped to each company. Plan key identifiers and dual-read rotation before rollout. Preserve old key access until encrypted values and tenant digests for all rows including trashed workers are reprocessed under a write lock or an approved versioned transition. Check uniqueness and recovery before retiring keys. Keep both fields hidden and out of activity events. No fallback plaintext.

## Migration inventory and safety

Approved 51 + 5 = 56. Parent keys precede workers, assignments, attendance and revisions. Reverse this order on disposable rollback. See the [exact inventory](S6_IMPLEMENTATION_PLAN.md).


The [bootstrap](../backend/tests/Integration/MariaDb/Bootstrap.php) requires 56 exact names, a pinned SHA-256 over the sorted migration basenames joined with LF without extensions or a final newline, and InnoDB. [Startup](../backend/tests/Integration/MariaDb/run.php) reports 56. Validate every future inventory change in an approved isolated environment before replacing the digest. Keep the tenant, local server, data-directory, read/write, activity log, queue and private filesystem checks. Inspect migration history and DDL after any partial failure before considering a retry.

## S6.2.1 native MariaDB inspection

Reconstructed construction_management_s5_testing on loopback MariaDB 10.4.32. The database default is utf8mb4_unicode_ci. All 56 base tables used InnoDB. The 51-definition baseline produced 52 tables. The four additions have 51 columns, 17 checks and 13 restrictive foreign keys. No cross-schema references. Reviewed SHOW CREATE TABLE for both existing parents plus the four tables below against information_schema columns, indexes and constraint metadata. Both parent links use unsigned BIGINT, including nullable users.company_id and required projects.company_id. Existing primary keys remain in place. The only additions on the parents are:

- projects_tenant_identity UNIQUE projects(company_id,id)
- users_tenant_identity UNIQUE users(company_id,id)

The following definitions were read from the isolated server immediately after batch 2. MariaDB reports JSON as checked binary-collated LONGTEXT. Omitted delete and update clauses below resolved to RESTRICT in referential metadata. Runtime sequence positions are excluded. These are inspection records. Use the original Laravel migrations for installation. See the [verification report](S6_IMPLEMENTATION_PLAN.md) for outcomes and limitations.

### workers

```sql
CREATE TABLE `workers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` bigint(20) unsigned NOT NULL,
  `name` varchar(200) NOT NULL CHECK (octet_length(trim(`name`)) > 0),
  `phone` varchar(50) DEFAULT NULL,
  `cnic_encrypted` text DEFAULT NULL,
  `cnic_lookup_digest` char(64) DEFAULT NULL,
  `trade` varchar(100) NOT NULL CHECK (`trade` in ('mason','helper','electrician','plumber','carpenter','painter','steel_fixer','operator','welder','supervisor','other')),
  `daily_rate` decimal(12,2) DEFAULT NULL CHECK (`daily_rate` >= 0),
  `joining_date` date DEFAULT NULL,
  `status` varchar(16) NOT NULL CHECK (`status` in ('active','inactive')),
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `company_id` (`company_id`,`id`),
  UNIQUE KEY `company_id_2` (`company_id`,`cnic_lookup_digest`),
  KEY `s6_1_co_status_trade` (`company_id`,`status`,`trade`),
  KEY `s6_1_co_name` (`company_id`,`name`),
  CONSTRAINT `workers_ibfk_1` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`cnic_encrypted` is null and `cnic_lookup_digest` is null or `cnic_encrypted` is not null and octet_length(trim(`cnic_encrypted`)) > 0 and `cnic_lookup_digest` is not null and octet_length(`cnic_lookup_digest`) = 64)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### project_workers

```sql
CREATE TABLE `project_workers` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` bigint(20) unsigned NOT NULL,
  `project_id` bigint(20) unsigned NOT NULL,
  `worker_id` bigint(20) unsigned NOT NULL,
  `start_date` date NOT NULL,
  `end_date` date DEFAULT NULL,
  `daily_rate` decimal(12,2) NOT NULL CHECK (`daily_rate` >= 0),
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `company_id` (`company_id`,`project_id`,`worker_id`,`id`),
  KEY `s6_2_co_project_start_date_end_date` (`company_id`,`project_id`,`start_date`,`end_date`),
  KEY `s6_2_co_worker_project_start_date_end_date` (`company_id`,`worker_id`,`project_id`,`start_date`,`end_date`),
  CONSTRAINT `project_workers_ibfk_1` FOREIGN KEY (`company_id`, `project_id`) REFERENCES `projects` (`company_id`, `id`),
  CONSTRAINT `project_workers_ibfk_2` FOREIGN KEY (`company_id`, `worker_id`) REFERENCES `workers` (`company_id`, `id`),
  CONSTRAINT `project_workers_ibfk_3` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`end_date` is null or `end_date` >= `start_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### worker_attendance

```sql
CREATE TABLE `worker_attendance` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` bigint(20) unsigned NOT NULL,
  `project_id` bigint(20) unsigned NOT NULL,
  `worker_id` bigint(20) unsigned NOT NULL,
  `project_worker_id` bigint(20) unsigned NOT NULL,
  `attendance_date` date NOT NULL,
  `status` varchar(16) NOT NULL CHECK (`status` in ('present','absent','half_day','leave')),
  `check_in` time DEFAULT NULL,
  `check_out` time DEFAULT NULL,
  `overtime_hours` decimal(5,2) NOT NULL DEFAULT 0.00 CHECK (`overtime_hours` >= 0),
  `remarks` varchar(255) DEFAULT NULL,
  `marked_by` bigint(20) unsigned NOT NULL,
  `trade_snapshot` varchar(100) NOT NULL CHECK (`trade_snapshot` in ('mason','helper','electrician','plumber','carpenter','painter','steel_fixer','operator','welder','supervisor','other')),
  `daily_rate_snapshot` decimal(12,2) NOT NULL CHECK (`daily_rate_snapshot` >= 0),
  `lock_version` int(10) unsigned NOT NULL DEFAULT 1 CHECK (`lock_version` > 0),
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `worker_id` (`worker_id`,`attendance_date`),
  UNIQUE KEY `company_id` (`company_id`,`id`),
  UNIQUE KEY `company_id_2` (`company_id`,`id`,`marked_by`),
  KEY `s6_3_co_project_day_worker` (`company_id`,`project_id`,`attendance_date`,`worker_id`),
  KEY `s6_3_co_day_worker` (`company_id`,`attendance_date`,`worker_id`),
  KEY `s6_3_co_worker` (`company_id`,`worker_id`),
  KEY `s6_attendance_assignment_fk` (`company_id`,`project_id`,`worker_id`,`project_worker_id`),
  KEY `s6_3_project_worker` (`project_worker_id`),
  KEY `s6_3_co_marked_by` (`company_id`,`marked_by`),
  CONSTRAINT `worker_attendance_ibfk_1` FOREIGN KEY (`company_id`, `project_id`) REFERENCES `projects` (`company_id`, `id`),
  CONSTRAINT `worker_attendance_ibfk_2` FOREIGN KEY (`company_id`, `worker_id`) REFERENCES `workers` (`company_id`, `id`),
  CONSTRAINT `worker_attendance_ibfk_3` FOREIGN KEY (`company_id`, `project_id`, `worker_id`, `project_worker_id`) REFERENCES `project_workers` (`company_id`, `project_id`, `worker_id`, `id`),
  CONSTRAINT `worker_attendance_ibfk_4` FOREIGN KEY (`company_id`, `marked_by`) REFERENCES `users` (`company_id`, `id`),
  CONSTRAINT `worker_attendance_ibfk_5` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`),
  CONSTRAINT `CONSTRAINT_1` CHECK (`status` in ('present','half_day') or `check_in` is null and `check_out` is null and `overtime_hours` = 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### worker_attendance_revisions

```sql
CREATE TABLE `worker_attendance_revisions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `company_id` bigint(20) unsigned NOT NULL,
  `worker_attendance_id` bigint(20) unsigned NOT NULL,
  `original_marked_by` bigint(20) unsigned NOT NULL,
  `corrected_by` bigint(20) unsigned NOT NULL,
  `corrected_at` datetime(6) NOT NULL,
  `reason` text NOT NULL CHECK (octet_length(trim(`reason`)) > 0),
  `previous_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`previous_values`)),
  `updated_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (json_valid(`updated_values`)),
  `version` int(10) unsigned NOT NULL CHECK (`version` > 0),
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `worker_attendance_id` (`worker_attendance_id`,`version`),
  KEY `company_id` (`company_id`,`worker_attendance_id`,`original_marked_by`),
  KEY `s6_4_co_worker_attendance_corrected_at` (`company_id`,`worker_attendance_id`,`corrected_at`),
  KEY `s6_4_co_original_marked_by` (`company_id`,`original_marked_by`),
  KEY `s6_4_co_corrected_by` (`company_id`,`corrected_by`),
  CONSTRAINT `worker_attendance_revisions_ibfk_1` FOREIGN KEY (`company_id`, `worker_attendance_id`, `original_marked_by`) REFERENCES `worker_attendance` (`company_id`, `id`, `marked_by`),
  CONSTRAINT `worker_attendance_revisions_ibfk_2` FOREIGN KEY (`company_id`, `original_marked_by`) REFERENCES `users` (`company_id`, `id`),
  CONSTRAINT `worker_attendance_revisions_ibfk_3` FOREIGN KEY (`company_id`, `corrected_by`) REFERENCES `users` (`company_id`, `id`),
  CONSTRAINT `worker_attendance_revisions_ibfk_4` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
