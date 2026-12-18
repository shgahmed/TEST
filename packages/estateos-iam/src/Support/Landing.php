<?php

namespace EstateOS\IAM\Support;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Models\Membership;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/** Authorized landing page after login / context switch (spec: redirect to authorized landing page). */
class Landing
{
    public static function routeFor(Membership $m): string
    {
        $auth = app(AuthorizationService::class);
        $manifest = app(Manifest::class);
        $candidates = array_filter([
            DB::table('iam_user_preferences')->where('user_id', $m->user_id)->value('landing_page'),
            app(\EstateOS\IAM\Services\SecurityPolicyService::class)->get((int) $m->organization_id, 'user_types')[$m->user_type]['landing'] ?? null,
            'iam.dashboard',
        ]);
        foreach ($candidates as $route) {
            foreach ($manifest->pages() as $p) {
                if ($p['route_name'] === $route && Route::has($route) && $auth->decide($m, $p['permission'])->allowed) {
                    return $route;
                }
            }
        }

        return 'iam.profile';
    }
}
