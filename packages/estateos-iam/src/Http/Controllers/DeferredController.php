<?php

namespace EstateOS\IAM\Http\Controllers;

/**
 * Sitemap pages whose features are scheduled for a later phase render an explicit
 * "not available in this build" screen. Their command endpoints are NOT registered,
 * so nothing can stub-succeed (spec section 12).
 */
class DeferredController extends Controller
{
    public const REASONS = [
        'groups' => 'User groups (P2). Groups will carry membership only — never implicit permissions.',
        'service-accounts' => 'Service accounts (P2): owner, purpose, hashed expiring tokens, no interactive login.',
        'access-reviews' => 'Access review campaigns and certification (P2).',
        'conditions' => 'Standalone conditional-permission editor (P1). Typed conditions are already enforced by the authorization engine and can be attached to direct grants through the API payload.',
        'approvals' => 'Approval inbox (P1): maker-checker, quorum, delegation. Protected privilege changes currently use the documented bootstrap procedure.',
        'approvals.detail' => 'Approval request detail (P1).',
        'workflows' => 'Versioned approval workflows (P1).',
        'authority-limits' => 'Amount-based authority limits per currency (P1).',
        'delegations' => 'Time-bound approval delegation (P1).',
        'sso' => 'SSO providers via OIDC (P2). Not faked: no provider is configured.',
    ];

    public function show(string $pageId)
    {
        return $this->page($pageId, [
            'deferred' => [
                'reason' => self::REASONS[$pageId] ?? 'This screen is planned for a later phase.',
            ],
        ], 'IAM/Deferred');
    }
}
