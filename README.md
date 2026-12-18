# EstateOS Core IAM

A reusable Identity & Access Management module for Laravel applications, built to the
`IAM_Dashboard.md` spec and the `IAM_Dashboard.sitemap`.

- `packages/estateos-iam/`: the Composer package (`estateos/iam`, namespace `EstateOS\IAM`).
- `host/`: a demo Laravel 12 application that installs the package and adds a sample
  property hierarchy (company → property → building → floor → unit) plus property-module permissions.

> **Status: working implementation, not production-certified.** The P0 scope is implemented and tested.
> The P1/P2 features listed under "Not available in this build" are shown as unavailable on purpose.
> Before production use you need an independent security review, a penetration test and an operational
> runbook (backups, key rotation, mail, queue supervision).

## Stack

Laravel 12 · PHP 8.3 · Fortify (login, reset, TOTP 2FA) · Inertia 3 + Vue 3.5 · Tailwind 4 · ApexCharts ·
MySQL 8. No Spatie Permission (see `docs/DECISIONS.md`, D-03).

## Run the demo host (Windows / Laragon)

The Laragon PHP build has the `zip` extension turned off, so pass it explicitly to Composer.

```powershell
cd C:\Users\ELEGANT\Desktop\IAM\host
php -d extension=zip C:\composer\composer.phar install
npm install
npm run build
php artisan migrate:fresh --seed
php artisan serve
```

Run a queue worker in a second terminal (it generates the CSV exports):

```powershell
php artisan queue:work
```

- Database: `iam_claude` on `127.0.0.1:3306` (`.env`). Tests use a separate `iam_claude_test` database.
- `migrate:fresh --seed` **drops every table in `iam_claude`**. Run it only on the demo database.
- Demo data (synthetic, `*.test` emails) is seeded only when `APP_ENV` is `local` or `testing`, and only if
  `IAM_DEMO_PASSWORD` (15+ characters) is set in `.env`. All demo accounts share that password.
  No password is stored in source code.

| Account | Role | Notes |
|---|---|---|
| `tanveer@estateos.test` | Super Admin | Must enrol MFA at first sign-in (the authenticator QR code is shown) |
| `nusrat@estateos.test` | Admin / Organization Admin | Must enrol MFA |
| `farhana@estateos.test` | Admin with a scoped User Administrator role (CasaBleu only) | Must enrol MFA; cannot archive users (explicit deny) |
| `rafiq@estateos.test` | Building Manager (Riverside Towers) | General user: no IAM admin screens |
| `ayesha@northwind.test` | Admin of a second tenant | Shows tenant isolation |

## Install the package in another Laravel 12 app

```powershell
composer config repositories.estateos-iam path ../packages/estateos-iam
composer require estateos/iam:@dev
php artisan vendor:publish --tag=iam-config
php artisan migrate
php artisan db:seed --class="EstateOS\IAM\Database\Seeders\IamCoreSeeder"
php artisan iam:bootstrap-admin admin@your-company.com --org-code=acme --org-name="Acme"
```

`iam:bootstrap-admin` prints a single-use invitation link. The administrator sets their own password, and
no password is ever generated or printed. Then wire the host:

1. **User model**: keep your own. Add Fortify's `TwoFactorAuthenticatable` trait and point `iam.user_model` at it.
2. **Inertia**: in `HandleInertiaRequests::share()` merge `\EstateOS\IAM\Support\InertiaShare::props($request)`.
   Resolve pages with `resolveIamPage()` and call `installIam(app)` from `resources/js/install.js` (see `host/resources/js/app.js`).
3. **Middleware**: append `EstateOS\IAM\Http\Middleware\SecurityHeaders` to the `web` group.
4. **Data scopes**: implement `EstateOS\IAM\Contracts\ScopeResolver` for your hierarchy (example:
   `host/app/Iam/LocationScopeResolver.php`) and set it as `iam.scope_resolver`. Without a resolver only
   organization-wide scope is available.
5. **Your own permissions**: add a YAML manifest in the sitemap format (example: `host/resources/iam/property-modules.yaml`),
   list it in `iam.manifests` and run `php artisan iam:sync-catalog`. Protect your own routes with
   `->middleware(['auth', 'iam', 'iam.can:property.units.view'])` and check record-level access with
   `app(\EstateOS\IAM\Authorization\Authorizer::class)->ensure($key, $target)`.
6. **Scheduler**: the package schedules `iam:expire-memberships`, `iam:outbox-dispatch` and `iam:prune`. Run `schedule:work` or a cron job.

## What is implemented

- **Authentication**: login by email or username, a generic error message for every failure, per-account and per-IP rate limits,
  progressive lockout with security alerts, password reset (single-use tokens), NIST-style password policy
  (15+ characters, blocklist, optional HIBP k-anonymity check), Argon2id hashing in the host, invitation-only onboarding.
- **MFA**: TOTP enrolment with QR code and confirmation, 8 single-use recovery codes, enforced for Super Admin and Admin types (a policy cannot switch this off),
  optional for everyone else, admin reset with step-up (refused for privileged users: needs independent approval, P1).
- **Sessions**: hashed session registry, idle and absolute timeouts, concurrent-session limit, revoke one or all sessions (self and admin),
  revocation enforced on the next request, session id rotated on login, MFA confirmation and context switch.
- **Tenancy**: memberships per organization, one validated context per request (taken from the server session, never from client input),
  context switch with session rotation, every query scoped by organization.
- **Authorization** (default deny): membership validity → role and direct grants → explicit deny wins → data scope
  (hierarchy with inheritance and own-record mode) → typed conditions → field policy. Step-up re-authentication for sensitive commands.
  Delegation guard: admins cannot grant beyond their own authority, cannot assign roles to themselves, cannot remove the last Super Admin.
- **Users**: list with filters, sorting, pagination and bulk status/assign (idempotent), six-tab create and edit wizard, detail
  (overview, roles and access, sessions, activity, status history), lifecycle state machine with reasons, lock/unlock,
  invitations, password reset links, clone, optimistic locking (409 on stale edits).
- **Roles and permissions**: role CRUD/clone/archive/compare, tri-state permission matrix with diff review, per-user exceptions
  with effective-access explanation, permission catalog synced from manifests, field permissions (hidden/masked/read-only).
- **Security**: typed, versioned policies (password, lockout, MFA, sessions, IP CIDR allow-list and access hours, account, sign-in methods,
  notifications, retention, user-type labels), alerts with acknowledge/resolve.
- **Audit**: append-only (MySQL triggers block UPDATE), SHA-256 hash chain verified by `php artisan iam:audit-verify`, secrets redacted,
  correlation ids, before/after diffs, audit/login/permission history screens, CSV exports (queued, signed and expiring download links,
  re-authorized at generation and download, formula-injection safe).
- **Dashboard** per spec §10: scoped KPIs, user-type donut, MFA coverage (N/A when nothing to measure), 7-day login trend in the
  viewer's time zone, action center, module usage.
- **Self service**: profile, password, MFA, sessions, preferences (language, time zone, landing page, channels).

## Not available in this build (shown as unavailable, never as fake success)

User groups, service accounts, access reviews, condition editor UI, approval inbox and workflows, authority limits, delegations,
SSO (OIDC/SAML) and bulk user import. Their pages explain why. Their commands are **not registered** on the server, and a test checks this.
The dashboard's "pending access reviews" figure shows "Not available".

## Tests

```powershell
cd C:\Users\ELEGANT\Desktop\IAM\host
php artisan test
npx vitest run
```

The tests run against the MySQL database `iam_claude_test` (create it once with `utf8mb4`).
Coverage by spec ID is in `docs/TRACEABILITY.md`.

## Useful commands

| Command | Purpose |
|---|---|
| `php artisan iam:sync-catalog` | Register permissions from all manifests (idempotent) |
| `php artisan iam:bootstrap-admin <email>` | Create the first Super Admin and print an invitation link |
| `php artisan iam:audit-verify` | Verify the audit hash chain |
| `php artisan iam:expire-memberships` | Expire memberships past their end date (scheduled) |
| `php artisan iam:prune` | Apply the retention policy to login events and exports (scheduled) |
