# Construction Management API

A Laravel 12 REST API providing the authentication and user-administration foundation for a construction management system.

> **Current scope:** this repository implements authentication and user management. Projects, sites, tasks, materials, budgets, and reports are not implemented yet.

## Features

- Laravel Sanctum bearer-token authentication
- Login rate limiting (5 attempts per minute)
- Current-user lookup and logout/token revocation
- Administrator-only user listing, creation, and deletion
- `admin`, `supervisor`, and `client` roles
- User phone, department, role, and status fields
- JSON API errors and request validation
- Protection against administrators deleting their own accounts

## Technology stack

| Component | Technology |
|---|---|
| Backend | PHP 8.2+, Laravel 12 |
| Authentication | Laravel Sanctum 4 |
| Database | SQLite by default; MySQL supported |
| Frontend tooling | Vite 7, Tailwind CSS 4, Axios |
| Tests | PHPUnit 11 |
| Formatting | Laravel Pint |

The `/` web route displays Laravel's default welcome page. Implemented business functionality is under `/api`.

## Roles and permissions

| Action | Admin | Supervisor | Client | Guest |
|---|:---:|:---:|:---:|:---:|
| Log in | Yes | Yes | Yes | Yes |
| View own profile / log out | Yes | Yes | Yes | No |
| List and create users | Yes | No | No | No |
| Delete another user | Yes | No | No | No |
| Delete own account | No | No | No | No |

Role checks currently live in `UserController`; there are no separate policies or role middleware yet.

## Requirements

- PHP 8.2 or newer with Laravel's standard extensions
- Composer
- Node.js and npm
- SQLite, or MySQL/MariaDB (for example through XAMPP)

## Installation

### Automated setup

```bash
composer run setup
```

This installs dependencies, creates `.env` if absent, generates the application key, runs migrations, and builds frontend assets.

For the default SQLite configuration, make sure the database file exists before migration:

```powershell
New-Item -ItemType File -Path database/database.sqlite -Force
php artisan migrate
```

### Manual setup

```powershell
composer install
Copy-Item .env.example .env
php artisan key:generate
New-Item -ItemType File -Path database/database.sqlite -Force
php artisan migrate
npm install
npm run build
```

On macOS/Linux, use `cp .env.example .env` and `touch database/database.sqlite` instead.

### MySQL / XAMPP

Create a database such as `construction_management`, then configure `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=construction_management
DB_USERNAME=root
DB_PASSWORD=
```

Start MySQL in XAMPP and run `php artisan migrate`.

### Create the first administrator

The default seeder creates `test@example.com` with password `password`, but with the default `client` role. It is for development only. Create an administrator with `php artisan tinker`:

```php
App\Models\User::create([
    'name' => 'System Administrator',
    'first_name' => 'System',
    'last_name' => 'Administrator',
    'email' => 'admin@example.com',
    'password' => 'change-this-password',
    'role' => 'admin',
    'status' => 'Active',
]);
```

The model automatically hashes assigned passwords.

## Running the application

Run only the local API server:

```bash
php artisan serve
```

The default URL is `http://127.0.0.1:8000`. The health check is `GET /up`.

Run the server, queue worker, log viewer, and Vite together:

```bash
composer run dev
```

## Authentication

Only `POST /api/login` is public. Send the login token to every other endpoint:

```http
Authorization: Bearer YOUR_TOKEN
Accept: application/json
Content-Type: application/json
```

Tokens have no application-defined expiration. Logout revokes only the token used for that request.

## API reference

| Method | Endpoint | Access | Description |
|---|---|---|---|
| `POST` | `/api/login` | Public | Authenticate and issue a token |
| `GET` | `/api/user` | Authenticated | Return the current user |
| `POST` | `/api/logout` | Authenticated | Revoke the current token |
| `GET` | `/api/users` | Admin | List users, newest first |
| `POST` | `/api/users` | Admin | Create a user |
| `DELETE` | `/api/users/{id}` | Admin | Delete another user |

### Log in

`POST /api/login` (limited to five attempts per minute)

```json
{
  "email": "admin@example.com",
  "password": "change-this-password"
}
```

Success — `200 OK`:

```json
{
  "message": "Login successful",
  "user": {
    "id": 1,
    "name": "System Administrator",
    "email": "admin@example.com",
    "role": "admin",
    "status": "Active"
  },
  "token": "1|example-token"
}
```

Invalid credentials return `401`; invalid input returns `422`; exceeding the rate limit returns `429`.

```bash
curl -X POST http://127.0.0.1:8000/api/login \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email":"admin@example.com","password":"change-this-password"}'
```

### Get current user

`GET /api/user` returns `200 OK` with:

```json
{
  "user": {
    "id": 1,
    "name": "System Administrator",
    "email": "admin@example.com",
    "role": "admin",
    "status": "Active"
  }
}
```

### Log out

`POST /api/logout` returns `200 OK`:

```json
{"message": "Logout successful"}
```

The bearer token used for logout becomes invalid.

### List users

`GET /api/users` requires an administrator and returns full user records, newest first:

```json
{
  "users": [
    {
      "id": 2,
      "name": "Site Supervisor",
      "first_name": "Site",
      "last_name": "Supervisor",
      "email": "supervisor@example.com",
      "phone": "03000000000",
      "role": "supervisor",
      "status": "Active",
      "department": "Operations",
      "email_verified_at": null,
      "created_at": "2026-10-16T10:10:00.000000Z",
      "updated_at": "2026-10-16T10:10:00.000000Z"
    }
  ]
}
```

### Create user

`POST /api/users` requires an administrator.

| Field | Required | Validation |
|---|:---:|---|
| `first_name` | Yes | String, maximum 100 characters |
| `last_name` | Yes | String, maximum 100 characters |
| `email` | Yes | Valid unique email, maximum 255 characters |
| `phone` | No | String, maximum 30 characters |
| `password` | Yes | Minimum 8 characters |
| `role` | Yes | `admin`, `supervisor`, or `client` |
| `department` | No | String, maximum 100 characters |

```json
{
  "first_name": "Ayesha",
  "last_name": "Khan",
  "email": "ayesha@example.com",
  "phone": "03001234567",
  "password": "secure-password",
  "role": "supervisor",
  "department": "Site Operations"
}
```

Success — `201 Created`:

```json
{
  "message": "User created successfully.",
  "user": {
    "id": 2,
    "first_name": "Ayesha",
    "last_name": "Khan",
    "email": "ayesha@example.com",
    "phone": "03001234567",
    "role": "supervisor",
    "status": "Active",
    "department": "Site Operations"
  }
}
```

The API composes `name`, hashes the password, and sets status to `Active`.

### Delete user

`DELETE /api/users/{id}` requires an administrator. It returns `200` when deleted, `404` when the ID does not exist, or `403` for insufficient permission or attempted self-deletion.

```json
{"message": "User deleted successfully."}
```

## Database

Application tables:

- `users` — credentials, profile, role, status, and department
- `personal_access_tokens` — Sanctum tokens

Framework-support tables include `password_reset_tokens`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, and `failed_jobs`.

Important `users` fields:

| Column | Notes |
|---|---|
| `id` | Primary key |
| `name` | Full display name |
| `first_name`, `last_name` | Nullable at database level |
| `email` | Unique login email |
| `password` | Hashed and hidden from JSON |
| `phone` | Nullable; maximum 30 characters |
| `role` | Defaults to `client` |
| `status` | Defaults to `Active` |
| `department` | Nullable; maximum 100 characters |
| `email_verified_at` | Nullable timestamp |
| `created_at`, `updated_at` | Laravel timestamps |

## Project structure

```text
app/Http/Controllers/Api/
  AuthController.php       Login, current user, logout
  UserController.php       Admin user operations
app/Models/User.php        User model and Sanctum integration
bootstrap/app.php          Routing and JSON exception handling
database/migrations/       Database schema
database/seeders/          Development seed data
resources/                 Blade, CSS, and JavaScript entry points
routes/api.php             API routes
routes/web.php             Default welcome route
tests/Feature/             API feature tests
```

## Testing and code quality

```bash
composer test
vendor/bin/pint --test
npm run build
php artisan route:list --path=api
```

The API tests cover login, unauthenticated JSON responses, administrator listing and creation, and creation validation.

## Error responses

| Status | Meaning |
|---:|---|
| `200` | Successful request |
| `201` | User created |
| `401` | Invalid credentials or missing/invalid token |
| `403` | Permission denied |
| `404` | User not found |
| `422` | Validation failed |
| `429` | Login rate limit exceeded |
| `500` | Unexpected server error |

Validation failures follow Laravel's JSON format:

```json
{
  "message": "The first name field is required. (and 4 more errors)",
  "errors": {
    "first_name": ["The first name field is required."],
    "email": ["The email field is required."]
  }
}
```

Always send `Accept: application/json`. API exceptions are configured to render as JSON.

## Security and production notes

- Never commit `.env` or production credentials.
- Use HTTPS so bearer tokens are encrypted in transit.
- Replace development credentials before deployment.
- Set `APP_ENV=production` and `APP_DEBUG=false` in production.
- Restrict CORS origins to trusted frontend domains.
- Consider token expiration, account-status enforcement, all-device logout, audit logs, and policies/middleware before production use.
- Currently, a user whose `status` is not `Active` is still allowed to log in.
- Run `php artisan optimize` after configuring production.

## Current limitations and roadmap

This is an authentication and user-management foundation, not yet a complete construction management product. Suggested next modules are:

1. Projects, construction sites, and project membership
2. Tasks, milestones, assignments, and progress tracking
3. Contractors, workers, and attendance
4. Materials, inventory, suppliers, and purchase orders
5. Estimates, budgets, expenses, invoices, and payments
6. Documents, drawings, site photos, and approvals
7. Safety incidents, inspections, and daily site reports
8. Notifications, audit logs, dashboards, and reporting
9. User update, activation/deactivation, password reset, and pagination

New modules should include migrations, models, authorization policies, request validation, API resources, tests, and updated endpoint documentation.

## License

Built on Laravel, which is licensed under the [MIT License](https://opensource.org/licenses/MIT).

## Site photo derivative worker

Derivative processing defaults to disabled. Set `SITE_PHOTO_DERIVATIVES_ENABLED=true`
only after the additive
derivative migration is applied and the worker PHP runtime can load GD with
JPEG, PNG and WebP decode support, WebP encoding, Fileinfo and EXIF. The worker
and web application must share the private local storage root. Enabled uploads
enqueue on the database connection and the dedicated `site-photos` queue.
Verify that the queue's reservation timeout exceeds the job timeout of 30
seconds. The database default reservation timeout is 90 seconds.

For isolated XAMPP verification, use the worker PHP binary with
`-d extension=gd`. On Windows, a supervisor can run one job per child using
`php -d extension=gd artisan queue:work database --queue=site-photos --once`.
Use a Windows Job Object or equivalent supervisor to enforce a process-tree
deadline below the reservation timeout (for example 45 seconds with the
default 90-second reservation), wait for child termination before
starting its replacement, and back off while idle. Verify process termination,
retry after reservation expiry, shared storage and available memory in the
deployment environment before unattended activation. Laravel's PHP timeout
requires PCNTL, which this Windows runtime lacks.

### Activation status and operational limits

The S5.7 acceptance tests used temporary GD activation and the isolated
MariaDB testing schema with migration
`2026_12_16_090000_create_site_photo_derivatives_table` applied. Permanent GD
activation and application of migration 50 to the development database remain
separate deployment steps. Confirm the worker and web runtimes, shared private
storage, available memory (the verified worker memory limit was 512 MB),
and database queue settings before enabling generation.

The isolated Windows verification demonstrated controlled process-tree
termination and restart, as well as interruption before metadata publication
and subsequent variant recovery. Deployment supervision still requires
configuration and verification. Actual reserved-job expiry and recovery after
a worker is terminated while holding its reservation, and actual ambiguous
database commit outcomes, remain unverified. The job permits three attempts
with backoff delays of 30 and 120 seconds. Keep the supervisor's execution
deadline and termination grace within the queue reservation window.

Generation applies JPEG EXIF orientation, preserves transparency, and creates
WebP derivatives without upscaling. PNG and WebP orientation metadata is
outside the processor's supported transformations, and source color profiles
are omitted from derivative output. The original bytes are retained.
Windows junction rejection was verified in reconciliation; creation and testing
of true symbolic links was unavailable in the verified Windows PHP runtime.

For an authorized activation rollback, disable derivative generation, stop new
backfill dispatch, and supervise in-flight workers until they exit. Preserve
pending metadata, stored files, and the additive migration. Authorized variant
requests fall back to the original when usable derivative metadata or files
are unavailable, including before migration 50. Existing usable derivatives
remain deliverable under the same photo authorization while generation is
disabled. Use a bounded reconciliation inspection to investigate pending work
and uncertain outputs. Historical backfill and physical orphan cleanup require
separate authorization. The reconciliation command provides inspection only.

### Bounded backfill and recovery

After applying the derivative migration, inspect a single active company with
`php artisan site-photos:backfill-derivatives --company=1 --limit=100 --dry-run`.
Dry-run works with generation disabled. Write mode also requires the feature
flag, the database jobs table, and a verified worker with the capabilities and
supervision described above. Both modes require a company and a scan limit
from 1 to 500. Use `--project=10` to narrow scope within that company,
`--batch-size=25` to change the page size within 1 to 100, and
`--after-id=<resume cursor>` to continue in ascending photo ID order. The limit
counts examined photos, including skips. Exit codes are 0 for a completed
scan, 1 for a prerequisite or processing failure, and 2 for invalid input.

Missing, older, or unusable variants can be prepared independently. A pending
variant must be at least 15 minutes old, or older when the configured
reservation and retry budget requires it. Any outstanding job for the photo,
including delayed, reserved, or expired-reservation jobs, blocks preparation.
The command reads queue identity metadata without deserializing job objects.
Legacy or malformed payloads and a dedicated queue over 1,000 rows make
unmatched work uncertain. Drain or investigate the queue before retrying.
Use `--retry-failed` for recognized transient storage or source-read failures.
Permanent input failures, unknown codes, and worker capability failures require
separate operator review.

Dispatch occurs after commit. Pending rows can outlive failed or missed
dispatch, and duplicates remain possible across the commit-to-dispatch
boundary. Exactly-once dispatch and processing are not guaranteed. The worker
validates and publishes only the requested variants.
An enclosing transaction rollback can leave an attempt-owned original outside
the upload controller's cleanup boundary. This pre-existing limitation was not
found in the current production upload paths. Backfill leaves originals and
historical derivative files in place. Future derivative cleanup must verify
references on the database writer and establish attempt ownership and worker
inactivity before removing any unreferenced file.

### Read-only derivative reconciliation

```text
php artisan site-photos:reconcile-derivatives --company=1 --limit=100 [--project=10] [--batch-size=25] [--after-id=0] [--entry-limit=1000]
```

Reconciliation inspects files and references. Backfill prepares and queues
generation. Reconciliation requires migration 50 and works while generation
is disabled. It scans up to 500 photo directories by ascending photo ID,
including soft-deleted photos, and up to 10,000 filesystem entries per run.
Version directories and unexpected entries consume the entry budget.
Resume after the last fully inspected photo. When a directory is partial,
raise the bounded entry limit or inspect it separately. With a project,
`--directory-photo=ID` inspects one known directory even if its photo row
is absent. The regular scan does not enumerate unknown photo IDs on disk.

The writer establishes references regardless of state or version. File
classifications distinguish usable ready files, invalid references, retained
historical files, recent unreferenced outputs, potentially active outputs,
stale candidates, and unsafe entries. Missing references and invalid metadata
are separate row counters. For live photos, use a scoped backfill dry-run to
assess whether a missing or invalid derivative can be recovered. Soft-deleted
photos retain their files. Unknown queue state blocks stale classification.
The reporting age is at least one hour and grows with the configured
reservation and retry budget. Timestamp age and an absent queue row cannot
establish worker inactivity. Exit codes are 0 for inspection results
including reported partial scans, 1 for a failed prerequisite or inspection,
and 2 for invalid input.

Physical cleanup requires separate authorization, bounded scope, canonical
path checks, and verified worker exclusion. Pause and drain live, reserved,
and restarting workers or use a shared exclusion mechanism that also governs
publication. Under that exclusion, recheck references on the writer,
including historical and deleted-photo rows, immediately before removal.
Leave files with uncertain ownership or commit outcomes in place. A row lock
alone cannot protect attempt files created outside the publication transaction.

### Daily site report PDF delivery

`GET /api/v1/projects/{id}/daily-reports/{reportId}/pdf` uses the authenticated
tenant and effective report permissions. Both `DAILY_REPORT_PDF_ENABLED` and
`DAILY_REPORT_PDF_RUNTIME_VERIFIED` default to false. Set neither until deployment
supervision and workload acceptance are complete. On a web runtime, configure
`DAILY_REPORT_PDF_PHP_BINARY` with the trusted absolute CLI PHP executable;
the CLI must provide GD JPEG/PNG/WebP, Fileinfo and EXIF. The test-only GD option
is process-local.

The request captures an authorized snapshot on the database writer and releases
the read transaction before image preparation and rendering. A private CLI child
receives only the authorized projection and source metadata through an attempt-owned
manifest. It runs image normalization, Blade and Dompdf without database queries.
The parent supervises its process handle with a monotonic deadline, samples the
workspace size, and terminates and waits for the child before cleanup. The child
cannot start subprocesses through the disabled PHP process execution functions.
PHP's child memory limit covers PHP-managed memory, including PDF output. Native
GD and process working-set limits require an independently verified OS supervisor.
The parent database reads, cleanup and response delivery are cooperative boundaries;
the child deadline is actively supervised. Workspace samples are not instantaneous
filesystem quotas. These distinctions must be considered in S5.8.6 acceptance.

The private filesystem lock allows one export at a time among processes sharing
the same storage root and supports OS release on normal process exit or crash.
The authenticated tenant/actor limiter allows five requests per minute. Multiple
hosts with separate storage roots require deployment-wide workload supervision.
The parent checks the complete authorized projection and relevant photo metadata
again after rendering and before creating the bounded-byte response. Publication
or permission changes at that point discard the document. This is a point-in-time
delivery check; previously downloaded documents remain with their recipients.
The workspace is removed before returning the PDF bytes, including on failures.

### Company document settings foundation

`company_document_settings` stores one set of validated presentation overrides per
company and document type. The registry currently defines only
`daily_site_report` and `daily_site_report_premium`, schema version 1. Settings
have a separate revision. A missing record resolves to defaults at revision 0.
An actual save starts at revision 1. Repeated saves of the same effective settings
leave the revision alone. Reset clears overrides and keeps the row with an
incremented revision when it changes the stored state. An invalid stored
configuration returns the complete defaults and retains its revision for recovery.
Reads do not write or repair records.

The domain service requires an active same-company administrator with
`company.view` and also `company.update` for writes. Client-role accounts are
excluded. Save and reset are audited in the write transaction. The company
foreign key follows the existing restrictive hard-delete pattern.

The settings API uses the existing company tenant middleware and settings
policy. The shared service normalizes the complete configuration and
serializes writes using the tenant company lock and optimistic revision.
Save and reset audit events commit with the settings transaction and record
the company, actor, document type, template, previous and new revisions and
changed keys. Reads and no-op writes create no settings audit events.
See the [frontend API contract](../docs/S5_FRONTEND_API_CONTRACT.md#company-document-settings)
for the routes, permission requirements, request example and response contract.

The PDF pipeline authorizes the report recipient and builds the existing
authorized projection before reading the report company's effective settings
from the writer. Optional sections can remove fields or skip authorized photo
selection. With the settings schema present, the premium A4 layout follows the registry
order of visible optional sections. Identity, project and work summary are
mandatory. With the default ordering, conditions and progress precede the
summary. With reordered sections, the summary precedes optional content. Photo admission,
publication, private storage and all export limits still apply. Client
projection continues to exclude company contacts, internal attribution and
review fields, workforce hours and man-hours, structured activities, materials,
internal issues and delays, general notes, safety notes and visitor notes.
Client heading, subtitle, footer and footer contact controls use server defaults
in the worker manifest. Only a verified, same-company managed logo may appear in an authorized client export.

The effective presentation, selected section layout and revision travel with
the digested worker manifest and participate in the final fingerprint check.
A changed snapshot returns the existing 409 after workspace cleanup. A missing
settings table is checked explicitly on the writer and preserves existing PDF
output. Other database errors propagate. Apply migration
`2026_12_29_090000_create_company_document_settings_table.php` before exposing
settings management in a deployment. PDF availability and activation flags
are unchanged by this integration. The premium template supports the registry's
branding colors, header and footer controls, report number and date styles,
spacing, section heading and progress presets, one or two photo columns,
optional captions and page numbering. Preview and production qualification
remain open.

### Managed company branding

The nullable companies.logo column holds a versioned, tenant-bound reference
with a random 128-bit asset ID, normalized file digest and keyed signature.
It fits the existing 255-character column. No migration is required. Keep
the existing APP_KEY (or retain it in APP_PREVIOUS_KEYS during rotation)
and private local disk together when restoring a deployment. Legacy strings
remain opaque. Upload intentionally replaces the reference without following
or removing the legacy target. Only a signed managed reference can be retired.

The company row lock serializes logo changes with profile edits. A fresh
exclusive PNG is written to the local private disk under
`companies/{tenant}/branding/logos/{asset}.png` and verified before saving.
Only the normalized image is retained. The transaction includes a single
`company.logo_uploaded`, `company.logo_replaced` or `company.logo_removed`
activity with actor, tenant, asset IDs and applicable dimensions. Failed
writes recheck the candidate against the writer. After commit, old files
are retired only after checking that the company no longer references them.
A crash or inaccessible filesystem can leave an unreferenced private file.
The implementation assumes a shared private local filesystem for all app nodes.

After report authorization, the renderer includes the current logo ID and
verified PNG in the render fingerprint and digest-protected manifest only when
enabled. The existing private child stages the PNG in its own workspace inside
Dompdf's local chroot. Eligible photographs consume their usual budget first.
If the remaining image or workspace allowance cannot fit the logo, the worker
keeps the company name. The logo fits a 32 mm by 16 mm area with its proportions
preserved. Final snapshot verification rejects changed branding with 409.
This disclosure is limited to existing approved PDF recipients including
assigned clients of published reports. The standalone image requires company
settings eligibility. See the [API handover](../docs/S5_FRONTEND_API_CONTRACT.md#company-logo-s5235).
