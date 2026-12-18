<?php

/*
|--------------------------------------------------------------------------
| EstateOS IAM configuration
|--------------------------------------------------------------------------
| These are local-development defaults, NOT approved production policy
| (see specification section 14). Per-organization values are stored in
| iam_security_policies and edited from the IAM Settings screens; the values
| here are used as defaults when an organization has not saved a policy.
*/

return [

    // Host integration points (spec section 1: contracts, not direct dependencies).
    'user_model' => env('IAM_USER_MODEL', 'App\\Models\\User'),
    'scope_resolver' => env('IAM_SCOPE_RESOLVER', \App\Iam\LocationScopeResolver::class),

    // Trusted manifests that register pages, routes and permission keys.
    'manifests' => [
        base_path('vendor/estateos/iam/resources/manifest/iam.sitemap.yaml'),
        // Host business modules register their permission keys here (no IAM code changes needed).
        resource_path('iam/property-modules.yaml'),
    ],

    'route_prefix' => 'iam',

    'pagination' => ['default' => 25, 'max' => 100],

    'mfa' => [
        // Privileged user types must enrol TOTP before reaching protected pages.
        'enforce_privileged' => (bool) env('IAM_MFA_ENFORCE_PRIVILEGED', true),
        'privileged_types' => ['super_admin', 'admin'],
    ],

    'session' => [
        // Idle timeout comes from SESSION_LIFETIME; absolute timeout enforced by middleware.
        'absolute_minutes' => (int) env('IAM_SESSION_ABSOLUTE_MINUTES', 720),
        'activity_write_seconds' => 60,
    ],

    'invitation_ttl_hours' => 72,

    'exports' => [
        'disk' => 'local',
        'ttl_minutes' => 60,
        'link_minutes' => 15,
    ],

    // Default security policies (typed; see EstateOS\IAM\Services\SecurityPolicyService).
    'policy_defaults' => [
        'password' => [
            'min_length' => 15,
            'max_length' => 128,
            'compromised_check' => 'local',   // local | hibp | off
            'reset_ttl_minutes' => 60,
        ],
        'mfa' => [
            'mandatory_privileged' => true,
            'mandatory_general' => false,
            'recovery_codes' => 8,
        ],
        'lockout' => [
            'max_attempts' => 5,
            'lock_minutes' => 15,
            'alert_threshold' => 10,
        ],
        'session' => [
            'idle_minutes' => 30,
            'absolute_minutes' => 720,
            'max_concurrent' => 5,
        ],
        'ip_rules' => [
            'enabled' => false,
            'allowed_cidrs' => [],
            'apply_to_types' => ['super_admin', 'admin'],
            'access_hours_enabled' => false,
            'access_hours_start' => '08:00',
            'access_hours_end' => '20:00',
            'access_days' => [0, 1, 2, 3, 4, 5, 6],
            'timezone' => 'Asia/Dhaka',
        ],
        'account' => [
            'inactivity_days' => 90,
            'expiry_reminder_days' => 30,
            'default_expiry_days' => null,
        ],
        'auth' => [
            'login_with_username' => true,
            'login_with_email' => true,
            'sso_enabled' => false,
        ],
        'notifications' => [
            'channels' => ['in_app', 'email'],
            'expiry_reminders' => true,
            'role_change_notices' => true,
        ],
        'retention' => [
            'audit_days' => 2555,
            'login_events_days' => 365,
            'export_hours' => 24,
            'legal_hold' => false,
        ],
        'user_types' => [
            'super_admin' => ['label' => 'Super Admin', 'landing' => 'iam.dashboard'],
            'admin' => ['label' => 'Admin User', 'landing' => 'iam.dashboard'],
            'general' => ['label' => 'General User', 'landing' => 'iam.profile'],
            'read_only' => ['label' => 'Read-only User', 'landing' => 'iam.profile'],
            'external' => ['label' => 'External User', 'landing' => 'iam.profile'],
        ],
    ],
];
