# EstateOS Core IAM — AI implementation specification
Version 1.0 | 2026-12-18 | Status: proposed build contract, not implemented

## 0. Instructions for the coding agent
Read this file and `IAM.sitemap` in full before coding. Inspect the existing repository, composer.lock, package lock, authentication, database conventions and tests. Do not overwrite working authentication or unrelated modules. Produce a requirement-to-route-to-test traceability checklist, migration plan and dependency compatibility report first. Implement in vertical slices; run tests and report actual results after each slice. Do not claim completion for mock UI, placeholders or untested code. Never put credentials in source or seed production passwords. Use synthetic demo data only. Ask for decisions only when existing architecture or security requirements conflict. Keep a decision log and document deviations. The original IAM.docx requirements are reproduced in Appendix A; this specification adds implementation decisions. Where they conflict, the explicit security rules below take precedence, subject to owner review.

## 1. Scope and architecture
Build an independent IAM bounded context with a standalone demo host and a reusable Composer package. Default target PHP 8.3+, Laravel 12, Vue 3, Inertia, Tailwind CSS 4, MySQL 8, Vite, Fortify, Spatie Permission, Lucide Vue, ApexCharts; Redis optional for cache/queue. These are proposed versions, not verified latest versions. Verify compatible versions and pin lockfiles. Prefer host authentication integration rather than a second identity store. Package owns IAM domain, migrations, policies, services, events, route registration and Vue components; host owns user model adapter, organization/property hierarchy, mail and business modules. Use contracts for IdentityProvider, ScopeResolver, PermissionRegistry, AuditWriter, ApprovalSubject and NotificationDispatcher. No direct dependency on property tables in core. Demo host supplies organization/company/property fixtures. Package provider publishes config, assets and migrations without overwriting host files. Namespace EstateOS\IAM. Keep controllers thin, FormRequests validate, policies authorize, services transact, resources redact, jobs reauthorize. Use explicit DTOs and dependency injection. No public registration by default. Do not build rent/accounting transactions; expose integration contracts for them.

## 2. Identity and tenancy model
Global user identity with unique normalized email and optional unique username (global in demo); organization membership carries tenant-specific status, roles and dates. Organization is isolation boundary; company/property/building/floor/unit form host-owned hierarchy. User may belong to multiple organizations but requests operate in exactly one validated context. Never trust organization ID from client, URL or header alone. Switch context via authenticated POST and validate membership; rotate context/session state and invalidate stale frontend data. Super Admin is a protected platform role, not ordinary tenant role. Cross-tenant support requires explicit selected context, reason, step-up MFA and audit; no blanket bypass of security controls. Admin operates within delegated organization and scopes. General, Read-only and External users have explicit grants only. External tenants/vendors see assigned records, not all property data. Service accounts have separate credentials, owner, purpose, expiry and revocation; no interactive login. Preserve historical actors after offboarding.

## 3. Authorization contract
Six layers: module, page, action, field, data and condition. Register stable semantic permission keys (`iam.users.view`, `iam.users.edit`, `property.leases.approve`) from trusted manifests, not arbitrary client strings. UI buttons map to business actions, not cosmetic controls. Every route and command must enforce server-side permission, target policy and scope. Use Spatie for role/grant primitives; do not assume it implements explicit deny, field masking or scoped authorization. Central AuthorizationService evaluates the complete decision. Do not use unconditional Gate::before super-admin allow. Default deny. Evaluate in order: valid authentication/account/membership and MFA; tenant boundary; protected operation and separation-of-duty rules; matching active role assignments/direct grants; explicit applicable deny wins; at least one complete allow path with its own scope and conditions; field policy. Never combine an action from role A with scope from unrelated role B. Direct grants require reason, expiry and approval for sensitive rights. Role inheritance optional P2, acyclic and tenant-bound. Group membership has no implicit grant in P0. Permission changes invalidate versioned caches and affected sessions before next protected request; fail closed on unavailable authorization dependencies. Never rely on frontend state. Return 404 for inaccessible target IDs where enumeration risk exists; 403 for denied action on visible target. Apply identical scope filters to lists, search, counts, charts, reports, exports, jobs and relations. Field modes most restrictive applicable rule wins (hidden > masked > read-only > editable); hidden fields omitted, masked values transformed server-side, unauthorized writes rejected. Typed conditions only, no eval or raw SQL: amount in minor units with currency, record status, owner, validity, business hours and closed period. Unknown predicate denies. Admin cannot grant permissions, scope or expiry beyond own delegable authority. Protect last eligible platform administrator; use transaction locks for concurrent changes. No self-escalation or self-approval.

## 4. User lifecycle and profile
Store source profile fields (Appendix A), separate authentication secrets and membership data. Normalize email; unique DB index; verify changes before replacing login email. Required full name, email, user type, organization, valid role/scope assignments and effective date. Expiry nullable and strictly after start; UTC storage, display user timezone. States: Pending -> Active after verification/approval and effective date; Active -> Inactive/Suspended/Locked/Expired; authorized reactivation after prerequisites; Archived terminal for normal UI. Lock is security restriction with reason/until, not a way to bypass suspension; track independent lock metadata. Expiry enforced synchronously on every protected request, scheduled job updates display status and revokes sessions. Invite/reset tokens random, hashed, single-use, expiring; never email passwords. First login setup via invitation. Admin reset revokes sessions, requires secure link. Self password change requires current password or recent step-up. Offboarding revokes sessions/tokens, cancels delegations and reassigns pending tasks or queues for administrator resolution. Never hard-delete historical actors. Bulk import preview validates each row, deduplicates, checks authority and returns row errors; explicit commit with idempotency key. Clone copies only permitted roles/scopes, never credentials, MFA or sessions. List filters: name/email/employee ID, type, status, role, company/property, MFA, last login, effective/expiry date, created by; server pagination default 25 max 100, stable sort allowlist. Export authorized columns only.

## 5. Authentication and session security
Fortify-backed login, email verification, reset and TOTP enrollment/recovery. Passkeys and SSO P2 adapters, not fake implementations. Mandatory MFA for privileged users; configurable for others. Enrollment before privileged access; recovery codes single-use and protected at rest. MFA reset requires step-up, verified recovery and independent approval for privileged targets. Argon2id where supported, calibrated cost; minimum 15 characters for password-only, support at least 64, compromised-password check, no routine expiry or arbitrary composition rules. Generic login/reset responses; throttle by normalized account and IP, progressive lockout with anti-DoS controls. CSRF on session routes, secure HttpOnly SameSite cookies, TLS, session regeneration after login/privilege change, no auth tokens in localStorage. Idle and absolute timeouts (proposed 30 min/12 h), configurable concurrency limit, session revocation on disable/expiry/reset/critical grant change. Store server-side sessions with user/context and last activity; revoke remember tokens too. Trusted proxy configuration before IP rules; CIDR validation, timezone-aware access hours. Step-up for grant changes, MFA reset, sensitive exports and platform operations. Security headers CSP/frame restrictions; sanitize rendered content; no raw HTML from users. API service tokens hashed, scoped, expiring, rate limited. Never log password, token, recovery code, session secret or MFA seed.

## 6. Approval and delegation
Separate approval authority from ordinary permission. Version workflows by organization, operation, scope, currency and amount; publish immutable versions. Requests contain immutable proposed diff, subject version, maker, workflow version, idempotency key. States draft/submitted/in_review/approved/rejected/returned/cancelled/applied/failed. Sequential and parallel steps with explicit all/quorum rules; reject/return reason required. No maker approval or duplicate vote; verify approver current permission, scope, authority and validity at decision and apply time. Final apply in transaction with subject version check; stale changes require resubmission. Delegation time-bound, scope subset, no chains or self-approval bypass; record original and acting approver. Escalation/reminders via queue; never auto-approve. P0 protected privilege changes use independent approval or documented bootstrap procedure; full configurable workflow P1. Example BDT 50,000 is illustrative, not a default production limit.

## 7. Data model and migration plan
Use host-compatible user IDs; new IAM entities ULID or bigint consistently. UTC timestamps; FK constraints; tenant-owned rows include organization_id and tenant-aware unique indexes. Restrict deletes for audit/history; cascade only ephemeral dependent rows. Use optimistic version columns for editable policy records and row locks for critical transitions. Proposed logical tables below; map to existing Laravel/Spatie tables rather than duplicating them.

| Entity/table | Essential columns and constraints |
|---|---|
| users, user_profiles | id, normalized_email unique, username unique nullable, password hash, verified_at; profile user_id unique, name, employee_id, phone, designation, department, manager, avatar, remarks |
| organizations, memberships | org id; membership org_id/user_id unique, type, status, starts_at, expires_at, version, lock metadata |
| roles, permissions | org_id nullable for protected templates, code, label, status, protected, version; permission key unique, module/page/action |
| role_assignments | membership_id, role_id, scope_set_id, starts_at, expires_at, assigned_by; indexed membership and validity |
| role_permissions, user_permissions | role or membership, permission, effect, scope_set_id, condition_set_id, validity, reason; explicit deny support |
| scope_sets, scope_entries | org_id, resource_type, resource_id, include_descendants, ownership_mode; host resolver validates hierarchy |
| field_permissions, permission_conditions | permission/grant reference, field key, mode; typed JSON predicate with schema version |
| user_groups, group_members | org_id, code, membership mapping unique |
| sessions, iam_session_metadata | session reference (not exposed secret), user, org, last_activity, revoked_at, device metadata |
| invitations, password_reset_tokens | hashed token, user, expiry, consumed_at; unique token hash |
| user_mfa_settings | encrypted TOTP secret or Fortify fields, confirmed_at, recovery metadata |
| service_accounts, service_tokens | org, owner, scope, hash, expiry, revoked_at, last_used_at |
| workflows, workflow_versions, workflow_steps | org, operation, version, immutable step config, quorum, authority rules |
| approval_requests, approval_decisions | org, maker, subject/version, diff, state, workflow version; unique request/step/approver |
| authority_limits, approval_delegations | org, actor/role, scope, amount minor units, currency, validity |
| audit_logs, login_events, status_history | org/context, actor, subject, event, redacted payload, timestamp, correlation_id, outcome |
| security_policies, security_alerts | org, typed config/version; alert severity/status/owner |
| user_preferences, notifications | user/context, locale, timezone, theme, landing page, channels; delivery state |
| access_reviews, review_items, outbox | org, reviewer, due date, decision; transactional event payload and idempotency key |

Migration order: host identity/org adapters; memberships; catalog/roles; scope sets/grants; auth/session metadata; approvals; audit/outbox; preferences/reports. Index tenant+status, tenant+created_at, actor+timestamp, permission key, grant validity and target identifiers. Seed idempotently: permission catalog, protected roles, sample organization and users only in local/testing; bootstrap admin through secure CLI invitation. Test migrate fresh and upgrade from existing schema. Never run destructive migrations on production automatically.

## 8. HTTP and integration contracts
`IAM.sitemap` defines page routes and command endpoints; route names stable. Use Inertia page GET with typed props, server-side pagination and validation error bags; command POST/PATCH with CSRF, FormRequest and policy. Commands return redirect with flash for Inertia or JSON for explicit API clients; no ambiguous mixed response. 422 validation, 409 stale version/conflict, 429 throttle. List response contains data, pagination, filters, allowed actions; never serialize raw Eloquent user or secret fields. Mutation payload includes version and reason for sensitive operations; bulk/approval operations idempotent. Example permission save: role ID, expected version, list of added/removed permission keys and scoped conditions; validate all changes atomically. API version `/api/v1/iam` only if host needs it, separate token guard and equivalent policies. Domain events UserInvited, MembershipStatusChanged, RoleGrantsChanged, ScopeChanged, SessionRevoked, ApprovalDecided, SecurityAlertRaised; transactional outbox for reliable notifications, deduped consumers. Queue jobs carry tenant/actor IDs and reauthorize, never trust serialized session context. Exports generated asynchronously, reauthorize at download, expire and audit. Use allowlisted sort/filter fields; no raw query interpolation.

## 9. UI/UX design system
EstateOS reference dashboard: navy sidebar #0F172A, indigo #4F46E5, canvas #F8FAFC, white cards, slate text, success #059669, warning #D97706, danger #DC2626. Inter/system font, 8px spacing, 12px card radius, 240px sidebar collapsible, 40–44px inputs, desktop 1920x1080 target, responsive 12-column grid. Sidebar grouped exactly as sitemap; global organization/company selector; breadcrumbs, search, notification bell, profile menu. Use reusable AppLayout, Sidebar, Header, StatCard, DataTable, FilterBar, StatusBadge, FormField, ScopeTree, PermissionMatrix, ConfirmDialog, AuditTimeline, EmptyState, ErrorState, Skeleton. Keyboard navigation, focus trap/restore, semantic labels, visible focus, contrast WCAG 2.2 AA target, text alongside status colors, responsive table overflow. Avoid tiny text and dashboard collage; each screen full workspace. No fake action buttons. All screens loading/empty/error/forbidden/saving/success states. User form six tabs as sitemap, validation per tab and server on submit; preserve non-secret draft fields, warn unsaved changes. Permission matrix tri-state group selection, indeterminate state, select visible only, search, compare diff, explicit deny/allow/inherit, scope and validity editor, effective preview with reason, protected cells disabled. Scope tree lazy-load authorized children, explicit inheritance indicators; no global checkbox escalation. Audit detail redacted before/after diff. Confirmation and reason for revoke/disable/archive; step-up where required. Dashboard cards link to prefiltered authorized list.

## 10. Dashboard metric definitions
All metrics scoped to current organization/company/property where meaningful; organization-level identity metrics must not be misleadingly filtered by property. Count distinct memberships for user counts; status buckets mutually exclusive at snapshot time. Total excludes archived by default; show pending/suspended separately if nonzero. Active sessions count unrevoked nonexpired sessions, not unique users. MFA coverage = enrolled eligible active human memberships / eligible active human memberships; zero denominator displays N/A. Role distribution uses primary user type (mutually exclusive), separate multi-role chart may exceed 100%. Login trend counts success/failure events per local calendar day, zero-fill missing dates. Expiring accounts: active memberships with expiry in next 30 days, exclude already expired. Action center counts actionable pending approvals, alerts and access reviews within viewer authority. Recent activities redacted and scoped. Module usage counts authorized page/action events, label denominator and time window. Sample source values 248 total, 216 active, 18 inactive, 5 locked, 9 expired, 87 sessions and 211/248 MFA are design fixtures only; revised denominator may change displayed MFA percentage. Never hardcode production metrics. Cache aggregates by tenant, scope hash, permission version and period; invalidate on relevant events. Show last updated and filter range.

## 11. Audit, privacy and operations
Append-only audit events for successful and denied sensitive operations, authentication, grants, status, sessions, exports, policy and approval changes. Record UTC timestamp, actor/subject, org, module/page/action, redacted diff, result/reason, correlation ID, IP/device where permitted. No raw session IDs or secrets. Separate restricted audit writer and reader; no edit/delete UI; retention via controlled job, legal hold and independent authorization. Tamper evidence via hash chain or immutable external sink; database admin access is not magically tamper-proof. Critical mutation and audit/outbox atomic; fail closed if required audit cannot be recorded. Configurable retention and privacy rules approved by owner, no invented legal compliance. Notifications in-app/email P0; SMS/push adapters P2; mandatory security events cannot be opted out. Queue retry/backoff and dead-letter monitoring. Scheduled expiry, delegation expiration, reminders, session cleanup and access reviews use overlap locks and idempotency. Monitor failed jobs, authorization errors, login anomalies and audit delivery; backup encrypted, test restore. Do not expose sensitive diagnostics to client.

## 12. Implementation phases and acceptance gates
P0 foundation: repository setup, host adapters, migrations, auth/MFA, context, authorization, user CRUD, roles/matrix, data scopes, sessions, audit, core dashboard and self-service. P1: field/conditional controls, full approvals/delegation, reports and alerts. P2: bulk advanced features, SSO/passkeys, service accounts, groups, role comparison/inheritance, access certification, advanced analytics. Sitemap priority is screen-level; advanced actions may be deferred and must be visibly unavailable, never stub-success. Deliver each phase with source, migrations, seeders, tests, screenshots, README and actual command output. Suggested commands after compatible dependencies installed: composer install; npm ci; configure .env from example; php artisan key:generate; php artisan migrate --seed (local only); npm run build; php artisan test; npm run test (configure Vitest); run Playwright e2e; start local server and queue worker. Production deploy uses reviewed migrations, cached config/routes, HTTPS, queue/scheduler and secret manager. No destructive commands without approval.

## 13. Mandatory test matrix / definition of done
- AUTH-01: valid login, invalid generic response, rate limit, verification, MFA challenge and recovery, reset replay denied, session fixation prevented.
- AUTH-02: inactive/locked/suspended/expired membership denied on next request; session and token revocation verified across devices; privileged MFA enforced.
- TEN-01: organization A cannot read/update/export/search/count organization B by forged URL, payload, nested relation, queue or context switch.
- RBAC-01: direct URL/API denied even when button manually enabled; deny overrides allow; no grant without complete role/scope path; expired grant denied.
- RBAC-02: admin cannot grant beyond delegable authority, self-escalate or disable last platform admin; concurrent requests cannot bypass invariant.
- FIELD-01: hidden field absent from JSON/export; masked field never leaks raw value; forbidden write rejected; conditional amount/status/time boundaries tested.
- USER-01: invitation replay denied, duplicate email rejected, status transition valid, offboarding preserves history, stale update 409, filters and pagination correct.
- APP-01: maker cannot approve, delegate cannot exceed authority, quorum correct, duplicate vote/idempotent apply, stale subject rejected, revocation before apply blocks.
- AUD-01: successful/failed sensitive action audited, secrets redacted, normal admin cannot alter history, rollback on required audit failure.
- UI-01: responsive at 375/768/1440/1920 widths, keyboard and screen reader checks, all buttons functional or explicitly deferred, permission-aware navigation, validation and error states.
- KPI-01: counts match scoped fixture data; zero denominator N/A; timezone and expiry boundary; no cross-tenant cache leak.
- PKG-01: clean standalone install and host integration without replacing existing user/auth; migrations upgrade safely; build and tests pass.
Use PHPUnit/Pest feature/unit tests, Vitest component tests, Playwright end-to-end; test with MySQL in CI for constraints/concurrency. Add static analysis, lint and dependency vulnerability checks. Definition of done: no critical authorization bypass, no secret leakage, route/catalog/sitemap consistency verified, tests actually executed, known gaps documented. Do not label production-ready without independent security review.

## 14. Decisions requiring owner confirmation before production
Host identity model and existing schema; organization isolation model; supported versions; legal retention and privacy; mandatory MFA recovery process; approval authority and currency limits; session duration; SSO provider; mail/SMS vendor; branding and localization. Defaults above allow local development but are not approved production policy. This specification is analysis and design, not a security certification or working application.

## 15. Source traceability
IAM.docx sections 1–4 -> sections 2,4,5; sections 5–6 -> sections 3,9 and sitemap; section 7 -> section 6; sections 8–9 -> section 11; section 10 and page 14 login activity chart -> section 10; section 11 -> section 7; sections 12–13 -> sections 3,12,13. Previous conversation dashboard and Laravel/Vue plan -> sections 1,9. Additional architecture, contracts, precedence, tests and metric definitions are proposed engineering decisions, not claims from external research. No external research was performed for this revision.

## Appendix A — Original IAM.docx text and tables (reference)
The following preserves source text/table content in document order. Embedded charts/diagrams are represented by their captions or surrounding text, not reproduced as images. Source prototype values are illustrative; implementation rules above govern.

Your existing requirements cover the fundamental aspects of User Management and Role-Based Access Control (RBAC). However, to develop a professional, enterprise-grade Property or Building Management System, I recommend expanding this module to include user lifecycle management, data-level permissions, authentication security, approval hierarchy, audit trails and administrative controls.

Below is a structured and expanded functional requirement specification that you can use in your Software Requirements Specification (SRS).

User Management & Access Control System

1. User Login and User Classification

Super Admin: Full access to the entire system, including system configuration, administrative settings, organizations and permission management.

Admin User: Access to all authorized functional modules within the assigned organization, excluding restricted system-level configurations.

General User: Role-based permissions shall be applied, and users shall perform activities according to their assigned privileges.

Read-Only User: Can view authorized information but cannot create, modify, approve or delete records.

External User: Restricted access for tenants, property owners, vendors and service providers.

A single user can be assigned multiple roles.

A single user can be assigned to multiple companies, properties, buildings or branches.

User-specific dashboard and navigation menus based on assigned roles.

Users shall be redirected to their authorized landing page after successful login.

Service accounts for authorized API and third-party integrations, managed separately from human users.

2. User Information and Profile Management

The following information should be maintained against each user.

| Field name | Requirement |

| --- | --- |

| User ID | System-generated unique ID |

| Username | Unique within defined account scope |

| Full name | Mandatory |

| Employee ID | Where applicable |

| Profile picture | Optional |

| Email address | Verified |

| Mobile number | Verified where required |

| Designation | Configurable |

| Department | Configurable |

| Company / Organization | Assigned |

| Branch / Location | Assigned |

| Property / Building | Assigned |

| Reporting manager | For approval hierarchy |

| User type | Admin, General, External, etc. |

| Assigned roles | Single or multiple |

| Account status | Active, Inactive, Locked, etc. |

| Effective date | Account activation date |

| Expiry date | Optional |

| Preferred language | User preference |

| Time zone | User preference |

| MFA status | Enabled / Disabled |

| Last login date and time | System-generated |

| Last password change | System-generated |

| Created by | System-generated |

| Created date and time | System-generated |

| Last modified by | System-generated |

| Last modified date and time | System-generated |

| Remarks | Optional |

Passwords must never be displayed or stored as plain text.

3. User Account Management

User creation, modification, activation, deactivation and expiration facilities.

User account invitation through email or secure activation link.

Self-password update and forgot-password facilities.

Administrative password reset with a secure reset link or temporary credential.

Force password change during first login or after an administrative reset.

User account lock and unlock facilities.

Automatic account deactivation upon reaching the expiry date.

Temporary user access with configurable validity periods.

User cloning facility to copy authorized roles and configurations from an existing user.

Bulk user creation through Excel or CSV import.

Bulk user activation, deactivation and role assignment.

User account reactivation with appropriate authorization.

User offboarding with immediate session and access-token revocation.

Transfer pending tasks and approval responsibilities before employee offboarding.

Prevention of duplicate user accounts.

Maintain user account status history.

User list with advanced searching, sorting, filtering and pagination.

Export authorized user information to Excel, CSV or PDF.

User profile self-update for permitted fields.

Preserve historical transaction references when a user is deactivated.

Recommended user account statuses

Pending

Awaiting activation or approval

Active

Authorized to access the system

Inactive

Administratively disabled

Locked

Restricted due to security or failed login attempts

Suspended

Temporarily restricted

Expired

Account validity period has ended

Archived

Retained for historical and audit purposes

4. Authentication and Login Security

Secure login using username or verified email and password.

Multi-Factor Authentication (MFA) through authenticator applications, passkeys or other approved methods.

MFA shall be mandatory for privileged administrative users and configurable for general users.

Configurable password policy, including minimum length and compromised-password checks.

Secure password hashing using Argon2id or an appropriate alternative.

Configurable maximum failed login attempts and temporary account lockout.

Rate limiting and protection against brute-force login attempts.

CAPTCHA or additional verification for suspicious login activities.

Automatic session timeout after a configurable period of inactivity.

Configurable concurrent login and active session limits.

Facility to view active login sessions and connected devices.

Logout from all devices.

Administrative termination of user sessions.

IP address restrictions for selected users or roles.

Configurable login access hours.

Login notification for new or suspicious devices.

Single Sign-On (SSO) integration with Microsoft Entra ID, Google Workspace or other identity providers.

Secure MFA recovery and backup-code management.

Re-authentication for sensitive operations.

Automatic session revocation following account suspension or critical permission changes.

Secure login and logout history.

Password reset tokens shall be single-use and time-limited.

Routine password expiration should not be mandatory unless required by organizational policy or regulatory requirements. Password changes should be enforced when compromise is suspected.

5. Permission and Role Management

This is one of the most important components of an enterprise software system.

I recommend implementing permission management at six different levels, rather than only page-level and button-level permissions.

Recommended multi-layer authorization architecture

5.1 Role Management

Create, modify, activate, deactivate and archive roles.

Define custom roles according to business requirements.

Maintain role name, role code, description and status.

Assign single or multiple roles to a user.

Clone an existing role to create a new role.

Maintain system-defined and user-defined roles separately.

Assign roles permanently or for a specific period.

Role-wise user list and permission summary.

User-wise assigned role and effective permission summary.

Role inheritance where required.

Prevent unauthorized modification of protected system roles.

Maintain role modification and assignment history.

Define incompatible roles to prevent conflicts of interest.

Preview permission changes before applying them.

Periodic review and certification of assigned roles.

5.2 Module and Page-Level Permission

Every software module shall be controlled through permission privileges.

Every individual page shall be controlled through permission privileges.

Menu and submenu visibility shall depend on assigned permissions.

Unauthorized pages shall not be accessible through direct URLs.

Dashboard widgets shall be visible according to user permissions.

Reports and report categories shall be controlled individually.

API endpoints shall enforce the corresponding authorization rules.

5.3 Button and Action-Level Permission

Every functional button or business operation under each page shall be mapped to an appropriate permission.

| Permission | Purpose |

| --- | --- |

| View | View records |

| Create | Create new records |

| Edit | Modify existing records |

| Delete | Delete permitted records |

| Submit | Submit for approval |

| Approve | Approve transactions |

| Reject | Reject transactions |

| Verify | Verify information |

| Authorize | Provide final authorization |

| Cancel | Cancel transactions |

| Reverse | Reverse completed transactions |

| Reopen | Reopen closed transactions |

| Close | Close records or activities |

| Post | Post accounting transactions |

| Unpost | Reverse accounting posting |

| Print | Print documents |

| Export | Export information |

| Import | Import information |

| Download | Download documents |

| Upload | Upload attachments |

| Assign | Assign tasks or responsibilities |

| Transfer | Transfer records |

| Share | Share authorized information |

| Configure | Change functional settings |

Important technical requirement: Hiding or disabling a button on the frontend is not sufficient security. Every protected operation must also validate permissions at the backend or API level.

5.4 Field-Level Permission

Individual sensitive fields should also be controlled through permission privileges.

| Information field | Example restriction |

| --- | --- |

| Tenant rent amount | Authorized finance users |

| Property purchase value | Management only |

| Owner bank information | Restricted finance users |

| Tenant identification number | Masked for general users |

| Employee personal information | Authorized HR or Admin |

| Vendor quotation amount | Procurement users |

| Discount percentage | Authorized approvers |

| Security deposit amount | Finance and management |

| Property profitability | Management only |

Field-level permission should support Hidden, Masked, Read-Only and Editable modes.

5.5 Data-Level Permission

This is particularly important for your Property Management Software because an organization may manage multiple properties, buildings and locations.

Hierarchical data access for a multi-property management system.

Data access privileges should be configurable based on organization, company, branch, project, property, building, floor, unit, department, cost center, assigned records, self-created records and subordinate users.

For example, a Building Manager assigned to Building A shall not be able to access Building B's tenants, rent collection, expenses or maintenance information unless explicitly authorized.

5.6 Conditional Permission

Permissions may also depend on specific business conditions.

| Condition | Example |

| --- | --- |

| Transaction amount | Manager can approve up to BDT 50,000 |

| Record status | Only draft invoices can be edited |

| Ownership | Users can edit their own records |

| Time period | Temporary access for seven days |

| Accounting period | Closed financial periods cannot be modified |

| Property assignment | Manager can approve assigned property expenses |

| Approval level | Final approval restricted to directors |

| Business hours | Selected activities restricted outside office hours |

6. Permission Matrix Design

The system should provide a centralized permission matrix for administrators to manage privileges efficiently.

Below is an example of how the permission configuration interface could function.

Role Permission Configuration

Interactive permission management prototype

Selected roleProperty Manager

30 of 54 permissions grantedSelect allClear

| Page / Module | View | Add | Edit | Delete | Approve | Export |

| --- | --- | --- | --- | --- | --- | --- |

| Property Setup |  |  |  |  |  |  |

| Building Setup |  |  |  |  |  |  |

| Tenant Management |  |  |  |  |  |  |

| Lease Management |  |  |  |  |  |  |

| Rent Collection |  |  |  |  |  |  |

| Expense Management |  |  |  |  |  |  |

| Maintenance |  |  |  |  |  |  |

| Financial Reports |  |  |  |  |  |  |

| User Management |  |  |  |  |  |  |

Reset example Copy permission JSON

This is an interactive design prototype. Changes do not affect any actual software system.

Additional facilities should include module-wise permission grouping, select all, deselect all, permission searching, role comparison, permission copying, effective permission preview and permission change history.

7. Approval Hierarchy and Workflow Management

User permissions and transaction approval authority should be maintained separately but integrated with each other.

Configurable multi-level approval hierarchy.

Department-wise and property-wise approval configuration.

Designation-wise approval authority.

Transaction amount-based approval limits.

Maker-Checker authorization system.

Sequential and parallel approval processes.

Temporary approval delegation during employee absence.

Substitute approver configuration.

Automatic escalation for pending approvals.

Approval reminder notifications.

Mandatory remarks during rejection or return.

Approval history and transaction tracking.

Prevention of self-approval for sensitive transactions.

Configurable approval requirements for user creation and permission changes.

Approval authority effective and expiry dates.

Example: Property expense approval workflow

Expense Entry

Accounts Officer — Maker

Verification

Building Manager — Checker

First-Level Approval

Finance Manager

Final Authorization

Director / Authorized Person

Payment Processing

Authorized Accounts User

8. User Activity and Audit Trail

The system shall maintain a comprehensive audit trail for security, accountability and compliance purposes.

| Audit information | Description |

| --- | --- |

| User ID | User performing the activity |

| Activity date and time | Exact system timestamp |

| Module name | Affected module |

| Page name | Affected page |

| Activity type | Create, Edit, Delete, Approve, etc. |

| Record reference | Transaction or record ID |

| Previous value | Information before modification |

| Updated value | Information after modification |

| IP address | Source IP address |

| Device information | Available device and browser information |

| Session ID | Associated login session |

| Activity status | Success or failure |

| Remarks | Reason or additional information |

The audit system should record login attempts, logout activities, user creation, user status changes, role assignments, permission changes, password reset events, financial modifications, record deletions, report exports and administrative activities.

Audit logs shall be tamper-resistant. No ordinary user or administrator should be permitted to modify historical audit records. Passwords, authentication tokens and other secrets must be excluded from audit logs.

9. User Notification and Preferences

Email, SMS, push and in-application notifications.

User-specific notification preferences.

Account activation and deactivation notifications.

Password reset and security notifications.

Role and permission change notifications.

Account expiry reminders.

Pending approval notifications.

Suspicious login alerts.

Configurable notification frequency.

User-specific language, date format and time zone.

Light mode and dark mode preferences.

Personalized dashboard widget configuration.

Favorite menus and frequently accessed pages.

Mandatory security notifications that users cannot disable.

10. User Management Dashboard

A dedicated administrative dashboard should provide a quick overview of user accounts, security and access-control activities.

User & Access Management

Identity, permissions and security overview

248

Total Users

216

Active Users

18

Inactive Users

5

Locked Users

9

Expired Users

87

Active Sessions

User distribution by role

Super Admin

4

Admin

12

General User

180

External User

52

Security overview

MFA enabled users

85.1%

211 of 248 users

Failed logins today

12

Suspicious login alerts

3

Expiring accounts

8

Login activity — Last 7 days

■ Successful logins

■ Failed logins

Administrative action center

Pending user approvals

6

Accounts expiring within 30 days

8

Security alerts requiring review

3

Pending permission reviews

11

Illustrative dashboard with sample business data.

11. Recommended Database Structure

As a software developer, you should consider maintaining separate relational tables instead of storing all user permissions directly in the user table.

| Table name | Purpose |

| --- | --- |

| Users | User account information |

| UserProfiles | Personal and professional information |

| UserTypes | User classification |

| UserStatuses | Account status master |

| Roles | Role definitions |

| UserRoles | User-to-role mapping |

| Modules | Software module master |

| Pages | Page definitions |

| Actions | Business action definitions |

| Permissions | Individual permission definitions |

| RolePermissions | Role-to-permission mapping |

| UserPermissions | Exceptional user-specific permissions |

| UserDataScopes | Company, property and building access |

| RoleDataScopes | Role-based data restrictions |

| FieldPermissions | Sensitive field restrictions |

| PermissionConditions | Conditional access rules |

| UserSessions | Active session management |

| UserLoginHistory | Login and logout history |

| UserStatusHistory | Account status changes |

| UserMFASettings | MFA configuration |

| PasswordResetTokens | Secure password recovery |

| ApprovalWorkflows | Approval process configuration |

| ApprovalWorkflowSteps | Individual approval levels |

| ApprovalDelegations | Temporary approval delegation |

| UserAuditLogs | User activity history |

| UserPreferences | Personal preferences |

| SecurityPolicies | System security configurations |

| UserNotifications | User-specific notifications |

Core entity relationship

Simplified conceptual ER diagram. Additional keys, scope relationships and constraints will be required during database implementation.

12. Recommended Development Priority

| Functional requirement | Priority |

| --- | --- |

| User creation and lifecycle management | P0 – Essential |

| Secure authentication | P0 – Essential |

| Role-based access control | P0 – Essential |

| Module and page-level permission | P0 – Essential |

| Button and action-level permission | P0 – Essential |

| Backend permission validation | P0 – Essential |

| Company and property-level data access | P0 – Essential |

| User session management | P0 – Essential |

| Audit trail | P0 – Essential |

| Administrative MFA | P0 – Essential |

| Field-level permission | P1 – High |

| Maker-Checker approval | P1 – High |

| Conditional permission | P1 – High |

| Temporary access and delegation | P1 – High |

| User security dashboard | P1 – High |

| Bulk user management | P2 – Enhancement |

| Single Sign-On integration | P2 – Enhancement |

| Role comparison and cloning | P2 – Enhancement |

| Advanced security analytics | P2 – Enhancement |

13. Important Architectural Recommendations

For a scalable and commercially viable enterprise application, I would establish the following mandatory architectural principles:

Deny by default: Unless permission is explicitly granted, access shall be denied.

Least privilege: Users shall receive only the permissions necessary for their responsibilities.

Separation of duties: The same person should not create and finally approve sensitive financial transactions.

Tenant isolation: Information belonging to different client organizations must remain isolated.

Centralized authorization: All modules and APIs should use a common permission-validation mechanism.

Permission conflict resolution: Define consistent rules for multiple roles, explicit denials and user-specific permission overrides.

Immediate access revocation: Deactivated users must lose access to protected resources and active sessions.

No privilege escalation: Administrators must not grant permissions beyond their authorized administrative scope.

Protected Super Admin: Even Super Admin activities must be audited, and sensitive security controls must not be bypassed.

Configurable permissions: Adding new business modules should not require redesigning the entire user management system.

Final recommendation

Instead of naming this module simply User Management, I recommend naming it Identity & Access Management (IAM).

It should contain the following submenus:

Identity & Access Management

User Management

User List · User Creation · User Groups

Role & Permission

Role Setup · Permission Matrix · User Permissions

Data Access Control

Company Access · Property Access · Field Permissions

Approval Management

Approval Hierarchy · Authority Limits · Delegation

Security Management

Password Policy · MFA · Session Management · IP Restrictions

Audit & Monitoring

Login History · Activity Logs · Permission History

Access Reports

User-wise Access · Role-wise Access · Security Reports

IAM Settings

User Types · Account Policies · Authentication Settings

This architecture can be reused across Property Management, ERP, Accounting, HRM, Inventory, Procurement, CRM and other enterprise software systems.

Design assumptions: I have assumed a multi-company, multi-property enterprise application with centralized administration and financial approval workflows. The proposed database structure, approval limits, sample dashboard figures and development priorities are recommendations and should be finalized according to your actual business model and technology stack.
