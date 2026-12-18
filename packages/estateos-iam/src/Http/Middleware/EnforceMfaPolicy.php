<?php

namespace EstateOS\IAM\Http\Middleware;

use Closure;
use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Models\UserProfile;
use EstateOS\IAM\Support\IamContext;
use Illuminate\Http\Request;

/**
 * iam.mfa-policy — privileged users must enrol MFA before any protected page;
 * users flagged by an admin reset must change their password first.
 */
class EnforceMfaPolicy
{
    private const ALLOWED_MFA = ['iam.profile.mfa', 'iam.cmd.profile.mfa.enroll', 'iam.cmd.profile.mfa.confirm', 'iam.cmd.profile.mfa.recover', 'iam.context.switch', 'logout', 'password.confirm', 'password.confirmation'];

    private const ALLOWED_PASSWORD = ['iam.profile.password', 'iam.cmd.profile.password.change', 'logout', 'password.confirm', 'password.confirmation'];

    public function __construct(private readonly IamContext $context, private readonly AuthorizationService $auth) {}

    public function handle(Request $request, Closure $next)
    {
        $route = (string) $request->route()?->getName();
        $m = $this->context->membership();

        if (UserProfile::where('user_id', $m->user_id)->value('must_change_password') && ! in_array($route, self::ALLOWED_PASSWORD, true)) {
            return redirect()->route('iam.profile.password')->with('warning', 'Please set a new password to continue.');
        }
        if ($this->auth->mfaRequiredButMissing($m) && ! in_array($route, self::ALLOWED_MFA, true)) {
            return redirect()->route('iam.profile.mfa')->with('warning', 'Your role requires multi-factor authentication. Enrol an authenticator app to continue.');
        }

        return $next($request);
    }
}
