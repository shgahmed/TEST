<?php

namespace EstateOS\IAM\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * iam.step-up — sensitive operations require a recent password confirmation.
 * Inertia clients receive a `step_up` validation error and show the
 * confirmation dialog, then resubmit (no redirect to a GET of a command URL).
 */
class RequireStepUp
{
    public function handle(Request $request, Closure $next)
    {
        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);
        if (time() - $confirmedAt > (int) config('auth.password_timeout', 900)) {
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json(['message' => 'Password confirmation required.', 'step_up' => true], 423);
            }

            return back()->withErrors(['step_up' => 'Confirm your password to continue.']);
        }

        return $next($request);
    }
}
