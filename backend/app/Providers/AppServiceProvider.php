<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::preventLazyLoading(! app()->isProduction());

        RateLimiter::for('auth.api', function (Request $request) {
            return Limit::perMinute(120)->by($request->user()->id ?? $request->ip());
        });

        RateLimiter::for('password.email', function (Request $request) {
            return Limit::perMinute(3)->by($request->ip());
        });

        RateLimiter::for('password.reset', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        $this->scheduleSanctumPruning();
    }

    /**
     * Schedule Sanctum expired-token pruning.
     */
    protected function scheduleSanctumPruning(): void
    {
        $this->app->booted(function () {
            $schedule = $this->app->make(\Illuminate\Console\Scheduling\Schedule::class);

            $schedule->command('sanctum:prune-expired --hours=24')
                ->daily()
                ->withoutOverlapping();
        });
    }
}
