<?php

namespace EstateOS\IAM\Http\Middleware;

use Closure;
use EstateOS\IAM\Authorization\Authorizer;
use Illuminate\Http\Request;

/** iam.can:<permission.key> — page/command-level server-side check (403). */
class RequirePermission
{
    public function __construct(private readonly Authorizer $authorizer) {}

    public function handle(Request $request, Closure $next, string $permission)
    {
        $this->authorizer->ensure($permission, null, $request->method() !== 'GET');

        return $next($request);
    }
}
