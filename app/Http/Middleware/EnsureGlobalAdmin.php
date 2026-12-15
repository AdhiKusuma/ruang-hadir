<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGlobalAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->hasGlobalAdminAccess(), 403, 'Fitur ini hanya tersedia untuk super admin.');

        return $next($request);
    }
}
