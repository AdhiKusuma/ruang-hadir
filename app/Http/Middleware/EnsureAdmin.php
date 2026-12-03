<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->isAdmin(), 403, 'Akses admin diperlukan.');

        if ($request->session()->get('admin_2fa_pending') === true) {
            return redirect()->route('login.confirmation');
        }

        return $next($request);
    }
}
