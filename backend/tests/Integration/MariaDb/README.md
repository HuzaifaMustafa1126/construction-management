# Daily report MariaDB regression suite

The CLI suite replays report and photo HTTP requests through the Laravel kernel with independent PHP workers. It covers 36 workflow and photo, 9 activity, 13 material, 8 workforce, and 13 aggregate contention cases (79 original cases), plus 24 derivative scenarios. It is outside the default PHPUnit test suites.

## Local execution

Run from the backend checkout with PHP CLI, PDO MySQL, and process creation enabled. Use a running local XAMPP MariaDB instance on loopback port 3306. Use the existing `construction_management_s5_testing` schema with all 51 repository migrations already applied, including `2026_12_29_090000_create_company_document_settings_table`, and InnoDB tables. The supplied test account must be able to create test fixtures and query InnoDB transaction and lock-wait metadata. Use an authorized local test login. Supply its password through the process environment if required.

PowerShell example:

```powershell
$env:S5_MARIADB_OPT_IN = '1'
$env:APP_ENV = 'testing'
$env:DB_CONNECTION = 'mysql'
$env:DB_DATABASE = 'construction_management_s5_testing'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:DB_USERNAME = '<local test username>'
$env:S5_XAMPP_DATA_DIR = '<absolute path to xampp/mysql/data>'
$env:S5_MARIADB_GD = '1' # XAMPP PHP when GD is disabled in php.ini
php -d extension=gd tests/Integration/MariaDb/run.php all
```

Replace `all` with `workflow`, `activities`, `materials`, `workforce`, `aggregate`, or `derivatives` for an individual group. When GD is already enabled in php.ini, omit S5_MARIADB_GD and the -d extension flag. Export `DB_PASSWORD` separately if needed. The suite bypasses the workspace environment file and refuses cached configuration, schema or server mismatches, alternate connection URLs, socket and read/write overrides, unexpected migrations, and a mismatched activity-log connection. It uses a distinct temporary directory for worker synchronization and all local disks and an in-memory rate-limit cache.

## Coordination and results

Each worker verifies the same database and server before handling a request. Worker A pauses after the intended lock is acquired. Worker B reaches a separate connection and attempts its operation. The coordinator proves the wait in `INNODB_LOCK_WAITS` before releasing A. The two date-race cases also synchronize immediately before the final writes, after both requests pass Form Request validation. Per-stage waits time out, and only processes started by the current coordinator are terminated.

The workflow group includes nine rejected-photo resubmission cases. They cover a duplicate submission, both edit and delete orderings, approval after resubmission, both publication-attempt orderings, and an audit failure before a competing valid resubmission. Each case checks the original rejection event, stored bytes, file inventory, and parent report. The worker's `photo-resubmission-audit` fault throws after inserting the attempted audit event so the scenario can verify that the failed event was rolled back.

Output contains scenario names, HTTP codes, connection IDs, event names, and group assertion counts. The runner returns a nonzero status if a group fails. Diagnostic files and fixture photo files remain in the operating system temporary directory, outside Git. Worker request files containing test-only tokens are removed after the worker run. Fixture rows are retained under random `S546-` tenants. Successful groups revoke their disposable API tokens. Existing data is compared before and after each group. The runner performs no schema changes or fixture resets.

If a guard fails, inspect the resolved schema, connection settings, migration state, or `S5_XAMPP_DATA_DIR` before retrying. If a barrier times out, check the named case and worker diagnostics in the newest `s5-mariadb-*` temporary directory. The test login needs visibility into both worker transactions. Failures before a lock wait generally indicate a request, authorization, fixture, or SQL matcher problem.

## Adding scenarios

Add cases to the scenario file for the nearest feature. Reuse the shared runner, structured fixtures, and database hash checks. Give both requests precise SQL targets, assert their HTTP and persisted outcomes and audit events, then emit the scenario result. Exercise both meaningful orderings and keep sequential setup or verification requests out of contention totals. Keep fixture credentials, worker diagnostics, and raw evidence outside the repository.

## Derivative concurrency and queue worker

The derivatives group requires a vacant dedicated site-photos database queue. It uses process-local activation only after the normal database guard, synthetic PNG originals, and a shared temporary private disk. The parent verifies the exact reader and writer identity and pins the database queue to the guarded MySQL connection and jobs table. The worker verifies the sole queued job identity before running queue:work --once on the dedicated queue. The fixture identities are random and disposable. Successful runs remove only their derivative rows, queue entries and disposable API tokens. Original synthetic photos and committed workflow evidence remain in the test schema; diagnostic files remain under the run's temporary directory, as for the original groups.

The SQL barrier pauses after the real parent photo lock and confirms the holder/waiter pair before releasing it. The processor wrapper verifies GD executes outside a transaction. Independent processing barriers pause after the real processor has generated files. These cases are reported with lock_wait_verified=false, including an actual interruption before publication. Sequential retry and queue worker cases also have this flag. Connection IDs and file hashes are emitted with each scenario. Retry failure injection is test-only and manual retry timing is not queue scheduling evidence.

Windows XAMPP PHP lacks PCNTL. A production supervisor must own its worker process tree and enforce an execution deadline plus termination grace below the 90-second database reservation window (job timeout 30 seconds, three attempts and backoff 30/120 seconds). A controlled temporary PHP process tree was successfully terminated with taskkill /PID <owned-parent> /T /F followed by a controlled restart. The test requires sufficient local process inspection and termination rights. Do not terminate workers by executable name. No service or startup task is installed by this suite, and production activation requires separately configured and verified ongoing supervision.
