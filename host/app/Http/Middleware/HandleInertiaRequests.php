<?php

namespace App\Http\Middleware;

use EstateOS\IAM\Support\InertiaShare;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** Shared props come from the IAM package (identity, context, authorized navigation, flash). */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            ...InertiaShare::props($request),
        ];
    }
}
