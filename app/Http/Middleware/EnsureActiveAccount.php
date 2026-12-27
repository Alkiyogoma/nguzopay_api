<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_if(! $user || $user->suspended_at, 403);
        if (! $user->hasVerifiedPhone() && ! ($user->email && $user->hasVerifiedEmail())) {
            abort_unless($request->routeIs('v1.me.show', 'v1.me.phone.*', 'v1.auth.logout*', 'v1.auth.verification.send'), 403, 'Verify your email or phone first.');
        }

        return $next($request);
    }
}
