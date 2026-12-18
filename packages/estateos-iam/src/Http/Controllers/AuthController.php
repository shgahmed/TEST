<?php

namespace EstateOS\IAM\Http\Controllers;

use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Models\Invitation;
use EstateOS\IAM\Rules\PasswordPolicy;
use EstateOS\IAM\Services\UserLifecycleService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/** Guest flows owned by IAM (login/reset/2FA screens are rendered via Fortify view hooks). */
class AuthController extends Controller
{
    public function showInvite(string $token)
    {
        $inv = Invitation::where('token_hash', hash('sha256', $token))->first();
        $valid = $inv && ! $inv->consumed_at && ! $inv->revoked_at && $inv->expires_at->isFuture();

        return Inertia::render('Auth/AcceptInvite', [
            'token' => $token,
            'valid' => $valid,
            // Only reveal the invited email once the (secret) token has been verified.
            'email' => $valid ? $inv->membership->user->email : null,
            'name' => $valid ? $inv->membership->user->name : null,
            'policy' => config('iam.policy_defaults.password'),
        ]);
    }

    public function acceptInvite(Request $request, string $token, UserLifecycleService $users)
    {
        $inv = Invitation::where('token_hash', hash('sha256', $token))->first();
        $user = $inv?->membership?->user;
        $request->validate([
            'password' => ['required', 'string', 'confirmed', new PasswordPolicy($user?->id, $user?->email, $user?->name)],
        ]);
        try {
            $users->acceptInvitation($token, $request->input('password'));
        } catch (DomainRuleException $e) {
            throw ValidationException::withMessages(['token' => $e->getMessage()]);
        }

        return redirect()->route('login')->with('status', 'Your password is set. Sign in to continue.');
    }
}
