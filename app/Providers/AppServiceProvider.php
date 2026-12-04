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

        // ── Login ─────────────────────────────────────────────────────────────
        // Keyed by employee_id + IP to prevent brute-force from a single address.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute(8)->by(strtolower((string) $request->input('employee_id')) . '|' . $request->ip());
        });

        RateLimiter::for('login-identify', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        // ── Attendance ────────────────────────────────────────────────────────
        // Each employee can only CHECK_IN and CHECK_OUT once a day, so 5/minute
        // per user is more than sufficient and prevents double-tap races.
        // Global IP limit set at 1500 to absorb shift-start burst from one NAT.
        RateLimiter::for('attendance', function (Request $request) {
            return [
                Limit::perMinute(5)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip()),
                Limit::perMinute(1500)->by('attendance-global'),
            ];
        });

        // ── Location status ───────────────────────────────────────────────────
        // JS polls this every ~2 s while the hold-button is active.
        // 60/min per user allows a 2-second poll cycle with comfortable headroom.
        // Global IP limit covers entire building on a single external IP.
        RateLimiter::for('location-status', function (Request $request) {
            return [
                Limit::perMinute(60)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip()),
                Limit::perMinute(3000)->by('location-global'),
            ];
        });

        // ── Face verification ─────────────────────────────────────────────────
        // A verification run takes 1–3 s; 20/min per user allows for a couple of
        // retries without being too lenient.
        RateLimiter::for('face', function (Request $request) {
            return Limit::perMinute(20)->by(($request->user()?->employee_id ?? 'guest') . '|' . $request->ip());
        });
    }
}
