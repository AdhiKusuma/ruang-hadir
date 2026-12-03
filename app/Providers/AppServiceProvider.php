<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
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
        Paginator::defaultView('vendor.pagination.ruang-hadir');

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(8)->by(strtolower((string) $request->input('employee_id')) . '|' . $request->ip());
        });

        RateLimiter::for('login-identify', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        RateLimiter::for('attendance', function (Request $request) {
            return Limit::perMinute(12)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip());
        });

        RateLimiter::for('location-status', function (Request $request) {
            return Limit::perMinute(12)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip());
        });

        RateLimiter::for('face', function (Request $request) {
            return Limit::perMinute(12)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip());
        });
    }
}
