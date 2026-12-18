# Decision log

| ID | Decision | Why | Consequence |
|---|---|---|---|
| D-01 | Ship IAM as a Composer package (`estateos/iam`) plus a separate demo host | The spec asks for a module that "can be used in any application". A host proves it installs without replacing the host's `User` model or auth | Host-specific pieces (location hierarchy, property permissions) live in `host/` and connect through contracts |
| D-02 | Routes, navigation and the permission catalog come from the sitemap YAML (`Manifest`) | One source of truth. Hosts add their own manifests (`iam.manifests`) | `iam:sync-catalog` is idempotent. Removed keys are deprecated, not deleted |
| D-03 | **No Spatie Permission** | The spec needs organization-scoped memberships, a scope set per assignment, explicit deny, validity windows, conditions and field rules. Spatie's global role model would need patching in every one of these places | `AuthorizationService` does the decision in a fixed order (membership → grants → deny → scope → conditions → field policy), cached per request and invalidated by a per-organization permission version |
| D-04 | Self service is a protected `self_service` role (organization scope, `own` ownership) assigned to every membership | Profile, password, MFA and sessions follow the same default-deny path as every other permission, with no special cases | `own` entries are ignored when working out "where a user sits" for admin targeting |
| D-05 | Records outside the viewer's scope return **404**, not 403 | Avoids revealing that a record exists in another tenant or another part of the hierarchy | Tests assert 404 for cross-tenant and out-of-scope access, and 403 for a missing permission |
| D-06 | Step-up (password re-confirmation, 15 minutes) for sensitive commands | Spec §5 asks for re-authentication on sensitive actions | `iam.step-up` middleware. The UI catches `step_up` errors, prompts for the password and retries once |
| D-07 | Audit log: append-only through MySQL `BEFORE UPDATE` triggers, plus a SHA-256 hash chain over canonical JSON | Tamper evidence without an external log service. MySQL reorders JSON keys, so hashes are computed over key-sorted JSON | Retention may remove only a contiguous head of the chain. Verification anchors on the oldest retained record. Deleting rows from the middle is detected |
| D-08 | Audit writes run in the same transaction as the business change | Spec: "rollback on required audit failure" | If the audit write fails, the business change does not happen (tested) |
| D-09 | Privileged MFA (Super Admin, Admin) cannot be disabled by policy. Privileged MFA reset is refused | Spec §5. Independent approval for privileged recovery belongs to the approvals feature (P1), which is deferred | The UI explains the refusal. A documented manual recovery procedure is needed in operations |
| D-10 | Deferred P1/P2 features render an explicit "not available" page and their commands are **not registered** | Spec: "never stub-success" | `PackageIntegrationTest` asserts that deferred command routes do not exist |
| D-11 | Exports are queued, re-authorized when generated and when downloaded, served through signed links that expire in 15 minutes, and protected against CSV formula injection | Spec export requirements. Large exports must not block requests | A queue worker must run (`php artisan queue:work`) |
| D-12 | Extra endpoint `POST /iam/commands/profile/mfa/confirm` (not in the sitemap) | TOTP enrolment needs a confirmation step that is separate from the sitemap's `enroll` action | Documented here. Same permission (`iam.profile.mfa.enroll`) |
| D-13 | Login failures are logged with reasons for admins. Users always see one generic message | Avoid account enumeration while keeping investigations possible | Unknown identifiers still run a dummy hash check to keep response times equal |
| D-14 | Invitations are only for `pending` memberships. Active users get a password-reset link instead | Re-inviting an active account would let an admin take it over | Enforced on the server and hidden in the UI |

## Known limitations

- Not production-certified: needs an independent security review, a penetration test, mail transport, queue and scheduler supervision, and backup/restore procedures.
- `php artisan serve` is single-threaded. Use PHP-FPM with Nginx or Apache for realistic performance.
- The frontend bundle is about 1.3 MB minified (ApexCharts and icons). Code splitting is a later optimisation.
- The dark theme preference is stored but only the light theme is styled.
- Bangla (`bn`) can be chosen as a preference, but the UI strings are English only.
- Seeded demo sessions are synthetic and mostly idle-expired, so "Active sessions" shows only real browser sessions.
