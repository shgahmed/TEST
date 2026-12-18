<?php

namespace EstateOS\IAM\Support;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Models\Export;
use EstateOS\IAM\Models\Membership;
use EstateOS\IAM\Http\Controllers\DeferredController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

/** Shared Inertia props: identity, context, permission-aware navigation, flash. Never raw models. */
class InertiaShare
{
    /**
     * Inertia's middleware calls share() before route middleware (iam.context) runs,
     * so every key is a closure evaluated at render time, computed once per request.
     */
    public static function props(Request $request): array
    {
        $memo = null;
        $get = function (string $key) use ($request, &$memo) {
            $memo ??= self::compute($request);

            return $memo[$key] ?? null;
        };

        return collect(['app', 'flash', 'auth', 'nav', 'notifications', 'exports'])
            ->mapWithKeys(fn ($k) => [$k => fn () => $get($k)])->all();
    }

    private static function compute(Request $request): array
    {
        $flash = [
            'success' => $request->session()->get('success'),
            'warning' => $request->session()->get('warning'),
            'error' => $request->session()->get('error'),
            'invite_url_dev' => $request->session()->get('invite_url_dev'),
            'bulk_errors' => $request->session()->get('bulk_errors'),
        ];
        $ctx = app(IamContext::class);
        if (! $ctx->has()) {
            return ['app' => ['name' => config('app.name')], 'flash' => $flash, 'auth' => null];
        }

        $user = $ctx->user();
        $m = $ctx->membership();
        $auth = app(AuthorizationService::class);
        $manifest = app(Manifest::class);
        $routeName = (string) $request->route()?->getName();
        $labels = app(\EstateOS\IAM\Services\SecurityPolicyService::class)->get((int) $m->organization_id, 'user_types');

        $nav = [];
        foreach ($manifest->groups() as $group) {
            $items = [];
            foreach ($group['pages'] as $pid) {
                $p = $manifest->page($pid);
                if (! ($p['navigation'] ?? false) || ! Route::has($p['route_name']) || ! $auth->decide($m, $p['permission'])->allowed) {
                    continue;
                }
                $items[] = [
                    'id' => $pid, 'label' => $p['label'], 'href' => route($p['route_name']), 'priority' => $p['priority'],
                    'deferred' => isset(DeferredController::REASONS[$pid]),
                    'active' => $routeName === $p['route_name'] || str_starts_with($routeName, $p['route_name'].'.'),
                    'exact' => $routeName === $p['route_name'],
                ];
            }
            // When an exact match exists in the group, prefix matches (e.g. iam.profile vs iam.profile.mfa) are not active.
            if (collect($items)->contains(fn ($i) => $i['exact'])) {
                $items = array_map(fn ($i) => ['active' => $i['exact']] + $i, $items);
            }
            $items = array_map(function ($i) { unset($i['exact']); return $i; }, $items);
            if ($items) {
                $nav[] = ['label' => $group['label'], 'items' => $items];
            }
        }

        $words = preg_split('/\s+/', trim($user->name));
        $initials = strtoupper(mb_substr($words[0] ?? '', 0, 1).mb_substr(end($words) ?: '', 0, 1));

        return [
            'app' => ['name' => config('app.name'), 'env' => app()->environment()],
            'flash' => $flash,
            'auth' => [
                'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'initials' => $initials, 'mfa' => $user->two_factor_confirmed_at !== null],
                'membership' => ['id' => $m->id, 'user_type' => $m->user_type, 'type_label' => $labels[$m->user_type]['label'] ?? $m->user_type],
                'organization' => ['id' => (int) $m->organization_id, 'name' => $m->organization->name],
                'organizations' => Membership::where('user_id', $user->id)->validNow()->with('organization')->get()
                    ->map(fn ($x) => ['id' => (int) $x->organization_id, 'name' => $x->organization->name])->values(),
                'preferences' => DB::table('iam_user_preferences')->where('user_id', $user->id)->first(['timezone', 'date_format', 'theme', 'locale']),
            ],
            'nav' => $nav,
            'notifications' => [
                'unread' => DB::table('iam_notifications')->where('user_id', $user->id)->whereNull('read_at')->count(),
                'items' => DB::table('iam_notifications')->where('user_id', $user->id)->orderByDesc('id')->limit(8)
                    ->get(['id', 'type', 'title', 'body', 'mandatory', 'read_at', 'created_at']),
            ],
            'exports' => Export::where('requested_by', $user->id)->where('organization_id', $m->organization_id)
                ->latest()->limit(5)->get()->map(fn ($e) => [
                    'id' => $e->id, 'type' => $e->type, 'status' => $e->expires_at?->isPast() ? 'expired' : $e->status, 'rows' => $e->row_count,
                    'created_at' => $e->created_at?->toIso8601String(),
                    'url' => $e->status === 'ready' && $e->expires_at?->isFuture()
                        ? URL::temporarySignedRoute('iam.exports.download', now()->addMinutes((int) config('iam.exports.link_minutes', 15)), ['export' => $e->id])
                        : null,
                ]),
        ];
    }
}
