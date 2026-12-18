<?php

namespace App\Actions\Fortify;

use App\Models\User;
use EstateOS\IAM\Rules\PasswordPolicy;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    /**
     * Validate and reset the user's forgotten password (IAM password policy).
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => ['required', 'string', 'confirmed', new PasswordPolicy($user->id, $user->email, $user->name)],
        ])->validate();

        $user->forceFill(['password' => $input['password']])->save();
    }
}
