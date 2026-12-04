<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceLoginLifetime
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::check()) {
            return $next($request);
        }

        $days = max(1, (int) (Setting::get('token_days') ?: 60));
        $startedAt = (int) $request->session()->get('login_started_at', 0);

        if ($startedAt === 0) {
            $request->session()->put('login_started_at', now()->timestamp);

            return $next($request);
        }

        if (now()->timestamp - $startedAt < $days * 86400) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'session' => 'Sesi login Anda telah berakhir. Silakan masuk kembali.',
        ]);
    }
}
