<?php

use EstateOS\IAM\Http\Controllers\AuditController as A;
use EstateOS\IAM\Http\Controllers\AuthController;
use EstateOS\IAM\Http\Controllers\DataAccessController as D;
use EstateOS\IAM\Http\Controllers\DeferredController;
use EstateOS\IAM\Http\Controllers\ProfileController as P;
use EstateOS\IAM\Http\Controllers\RoleController as R;
use EstateOS\IAM\Http\Controllers\SecurityController as S;
use EstateOS\IAM\Http\Controllers\UserCommandController as UC;
use EstateOS\IAM\Http\Controllers\UserController as U;
use EstateOS\IAM\Support\Manifest;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes generated from the trusted sitemap manifest
|--------------------------------------------------------------------------
| Every page and command comes from resources/manifest/iam.sitemap.yaml.
| PAGES / COMMANDS map sitemap ids to handlers. Pages without a handler render
| the explicit "not available" screen; commands without a handler are NOT
| registered at all (no stub success). ManifestTest asserts this mapping.
*/

$PAGES = [
    'dashboard' => [A::class, 'dashboard'],
    'users' => [U::class, 'index'],
    'users.create' => [U::class, 'create'],
    'users.detail' => [U::class, 'show'],
    'users.edit' => [U::class, 'edit'],
    'roles' => [R::class, 'index'],
    'roles.detail' => [R::class, 'show'],
    'permissions' => [R::class, 'matrix'],
    'user-permissions' => [R::class, 'userPermissions'],
    'permission-catalog' => [R::class, 'catalog'],
    'data-access' => [D::class, 'index'],
    'field-permissions' => [R::class, 'fieldPermissions'],
    'security' => [S::class, 'overview'],
    'sessions' => [S::class, 'sessions'],
    'alerts' => [S::class, 'alerts'],
    'login-history' => [A::class, 'loginHistory'],
    'audit-logs' => [A::class, 'auditLogs'],
    'permission-history' => [A::class, 'permissionHistory'],
    'reports.users' => [A::class, 'reportUsers'],
    'reports.roles' => [A::class, 'reportRoles'],
    'reports.security' => [A::class, 'reportSecurity'],
    'profile' => [P::class, 'profile'],
    'profile.password' => [P::class, 'password'],
    'profile.mfa' => [P::class, 'mfa'],
    'profile.sessions' => [P::class, 'sessions'],
    'profile.preferences' => [P::class, 'preferences'],
];
foreach (array_keys(S::POLICY_PAGES) as $policyPage) {
    $PAGES[$policyPage] = [S::class, 'policyPage', $policyPage];
}

// "page.action" => [handler, method, extra-arg?, step-up?]
$COMMANDS = [
    'users.export' => [UC::class, 'export', null, true],
    'users.bulk-status' => [UC::class, 'bulkStatus', null, true],
    'users.bulk-assign' => [UC::class, 'bulkAssign', null, true],
    'users.create.create' => [UC::class, 'create'],
    'users.detail.activate' => [UC::class, 'activate'],
    'users.detail.deactivate' => [UC::class, 'deactivate'],
    'users.detail.lock' => [UC::class, 'lock'],
    'users.detail.unlock' => [UC::class, 'unlock'],
    'users.detail.suspend' => [UC::class, 'suspend'],
    'users.detail.archive' => [UC::class, 'archive'],
    'users.detail.invite' => [UC::class, 'invite'],
    'users.detail.reset-password' => [UC::class, 'resetPassword', null, true],
    'users.detail.revoke-sessions' => [UC::class, 'revokeSessions'],
    'users.detail.clone' => [UC::class, 'clone'],
    'users.edit.edit' => [UC::class, 'edit'],
    'roles.create' => [R::class, 'create'],
    'roles.edit' => [R::class, 'edit'],
    'roles.archive' => [R::class, 'archive'],
    'roles.clone' => [R::class, 'clone'],
    'roles.compare' => [R::class, 'compare'],
    'roles.detail.assign' => [R::class, 'assign', null, true],
    'roles.detail.unassign' => [R::class, 'unassign'],
    'permissions.configure' => [R::class, 'configureMatrix', null, true],
    'user-permissions.configure' => [R::class, 'configureUserPermission', null, true],
    'data-access.assign' => [D::class, 'assign', null, true],
    'data-access.revoke' => [D::class, 'revoke'],
    'field-permissions.configure' => [R::class, 'configureFields', null, true],
    'mfa-policy.reset' => [S::class, 'mfaReset', null, true],
    'sessions.revoke' => [S::class, 'revokeSession'],
    'alerts.acknowledge' => [S::class, 'alertAction', 'acknowledge'],
    'alerts.resolve' => [S::class, 'alertAction', 'resolve'],
    'login-history.export' => [A::class, 'export', 'login-history', true],
    'audit-logs.export' => [A::class, 'export', 'audit-logs', true],
    'permission-history.export' => [A::class, 'export', 'permission-history', true],
    'reports.security.export' => [A::class, 'export', 'reports.security', true],
    'reports.users.export' => [A::class, 'export', 'reports.users', true],
    'reports.roles.export' => [A::class, 'export', 'reports.roles', true],
    'profile.edit' => [P::class, 'updateProfile'],
    'profile.password.change' => [P::class, 'changePassword'],
    'profile.mfa.enroll' => [P::class, 'enrollMfa', null, true],
    'profile.mfa.recover' => [P::class, 'recoverMfa', null, true],
    'profile.sessions.revoke' => [P::class, 'revokeSession'],
    'profile.preferences.edit' => [P::class, 'updatePreferences'],
];
foreach (array_keys(S::POLICY_PAGES) as $policyPage) {
    $COMMANDS[$policyPage.'.configure'] = [S::class, 'configure', $policyPage, true];
}

app()->instance('iam.route_map', ['pages' => $PAGES, 'commands' => $COMMANDS]);

/** Wrap a controller method so an extra fixed argument can be passed first. */
$bind = function (array $h) {
    [$class, $method, $extra] = $h + [2 => null];
    if ($extra === null) {
        return [$class, $method];
    }

    return function (...$args) use ($class, $method, $extra) {
        $params = request()->route()->parameters();

        return app()->call([app($class), $method], array_merge($params, ['pageId' => $extra, 'type' => $extra, 'action' => $extra]));
    };
};

// ---- Guest routes owned by IAM (Fortify registers /login, /forgot-password, /reset-password, /two-factor-challenge)
Route::middleware(['web', 'guest', 'throttle:20,1'])->group(function () {
    Route::get('/invite/{token}', [AuthController::class, 'showInvite'])->name('invite.accept')->where('token', '[A-Za-z0-9]{64}');
    Route::post('/invite/{token}', [AuthController::class, 'acceptInvite'])->name('invite.accept.store')->where('token', '[A-Za-z0-9]{64}');
});

Route::middleware(['web', 'auth', 'iam'])->group(function () use ($PAGES, $COMMANDS, $bind) {
    $manifest = app(Manifest::class);

    foreach ($manifest->pages() as $id => $page) {
        $handler = $PAGES[$id] ?? [DeferredController::class, 'show', $id];
        Route::get($page['path'], $bind($handler))
            ->name($page['route_name'])
            ->middleware('iam.can:'.$page['permission'])
            ->where(['user' => '[0-9]+', 'role' => '[0-9]+', 'request' => '[0-9]+']);

        foreach ($page['actions'] as $action) {
            $handler = $COMMANDS[$id.'.'.$action['id']] ?? null;
            if (! $handler) {
                continue; // deferred: endpoint intentionally absent
            }
            $method = strtolower($action['method']);
            $mw = ['iam.can:'.$action['permission'], 'throttle:iam-commands'];
            if (! empty($handler[3])) {
                $mw[] = 'iam.step-up';
            }
            Route::$method($action['endpoint'], $bind($handler))
                ->name('iam.cmd.'.$id.'.'.$action['id'])
                ->middleware($mw)
                ->where('target', $id === 'sessions' ? '[a-f0-9]{64}' : '[0-9]+');
        }
    }

    // Supporting endpoints (not sitemap pages).
    Route::get('/iam', fn () => redirect()->route(\EstateOS\IAM\Support\Landing::routeFor(app(\EstateOS\IAM\Support\IamContext::class)->membership())))->name('iam.home');
    Route::post('/iam/commands/profile/mfa/confirm', [P::class, 'confirmMfa'])->name('iam.cmd.profile.mfa.confirm')->middleware(['iam.can:iam.profile.mfa.enroll', 'throttle:10,1']);
    Route::post('/iam/context', [P::class, 'switchContext'])->name('iam.context.switch')->middleware('throttle:iam-commands');
    Route::post('/iam/notifications/read', [P::class, 'readNotifications'])->name('iam.notifications.read');
    Route::get('/iam/scope/children', [D::class, 'children'])->name('iam.scope.children');
    Route::get('/iam/exports/{export}/download', [A::class, 'download'])->name('iam.exports.download')->middleware('signed')->where('export', '[0-9A-Za-z]{26}');
});
