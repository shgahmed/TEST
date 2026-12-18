<?php

namespace App\Providers;

use App\Actions\Fortify\ResetUserPassword;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;

/**
 * Host Fortify wiring. Login, throttling, lockout, views and landing redirects are
 * configured by the IAM package (EstateOS\IAM\Support\FortifyIntegration).
 */
class FortifyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
    }
}
