<?php

namespace EstateOS\IAM;

use EstateOS\IAM\Authorization\AuthorizationService;
use EstateOS\IAM\Authorization\Authorizer;
use EstateOS\IAM\Authorization\FieldPolicy;
use EstateOS\IAM\Contracts\AuditWriter;
use EstateOS\IAM\Contracts\NotificationDispatcher;
use EstateOS\IAM\Contracts\ScopeResolver;
use EstateOS\IAM\Exceptions\DomainRuleException;
use EstateOS\IAM\Exceptions\StaleVersionException;
use EstateOS\IAM\Http\Middleware\EnforceMfaPolicy;
use EstateOS\IAM\Http\Middleware\EnsureAccountValid;
use EstateOS\IAM\Http\Middleware\RequirePermission;
use EstateOS\IAM\Http\Middleware\RequireStepUp;
use EstateOS\IAM\Http\Middleware\ResolveContext;
use EstateOS\IAM\Services\AuditLogger;
use EstateOS\IAM\Services\NotificationService;
use EstateOS\IAM\Support\FortifyIntegration;
use EstateOS\IAM\Support\IamContext;
use EstateOS\IAM\Support\Manifest;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class IamServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/iam.php', 'iam');

        $this->app->singleton(Manifest::class, fn () => new Manifest(config('iam.manifests')));
        $this->app->bind(ScopeResolver::class, fn ($app) => $app->make(config('iam.scope_resolver')));

        // Request/job scoped: never leak context or memoized grants between requests or queue jobs.
        $this->app->scoped(IamContext::class);
        $this->app->scoped(AuthorizationService::class);
        $this->app->scoped(FieldPolicy::class);
        $this->app->scoped(Authorizer::class);
        $this->app->scoped(\EstateOS\IAM\Services\SecurityPolicyService::class);

        $this->app->bind(AuditWriter::class, AuditLogger::class);
        $this->app->bind(NotificationDispatcher::class, NotificationService::class);
    }

    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        $this->publishes([__DIR__.'/../config/iam.php' => config_path('iam.php')], 'iam-config');
        $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'iam-migrations');
        $this->publishes([__DIR__.'/../resources/manifest' => resource_path('iam/manifest')], 'iam-manifest');

        $router->aliasMiddleware('iam.context', ResolveContext::class);
        $router->aliasMiddleware('iam.account-valid', EnsureAccountValid::class);
        $router->aliasMiddleware('iam.mfa-policy', EnforceMfaPolicy::class);
        $router->aliasMiddleware('iam.can', RequirePermission::class);
        $router->aliasMiddleware('iam.step-up', RequireStepUp::class);
        // Order matters: resolve context -> validate account -> enforce MFA.
        $router->middlewareGroup('iam', ['iam.context', 'iam.account-valid', 'iam.mfa-policy']);

        RateLimiter::for('iam-commands', fn (Request $r) => Limit::perMinute(60)->by('iam-cmd:'.($r->user()?->id ?? $r->ip())));

        FortifyIntegration::boot();

        $this->callAfterResolving(ExceptionHandler::class, function ($handler) {
            if (! method_exists($handler, 'renderable')) {
                return;
            }
            $handler->renderable(function (DomainRuleException $e, Request $request) {
                if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                    return response()->json(['message' => $e->getMessage(), 'errors' => [$e->field => [$e->getMessage()]]], 422);
                }

                return back()->withErrors([$e->field => $e->getMessage()])->withInput($request->except(['password', 'password_confirmation', 'current_password']));
            });
            $handler->renderable(function (StaleVersionException $e, Request $request) {
                if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                    return response()->json(['message' => $e->getMessage(), 'conflict' => true], 409);
                }

                return back()->withErrors(['version' => $e->getMessage()])->with('error', $e->getMessage());
            });
        });

        if ($this->app->runningInConsole()) {
            $this->commands([
                Console\SyncCatalog::class,
                Console\BootstrapAdmin::class,
                Console\ExpireMemberships::class,
                Console\VerifyAudit::class,
                Console\DispatchOutbox::class,
                Console\Prune::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command('iam:expire-memberships')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
            $schedule->command('iam:outbox-dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
            $schedule->command('iam:prune')->dailyAt('02:30')->withoutOverlapping()->onOneServer();
        });
    }
}
