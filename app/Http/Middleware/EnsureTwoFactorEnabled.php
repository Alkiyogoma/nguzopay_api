<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * DEVELOPMENT_PLAN §7: 2FA is mandatory for anyone who moves money or approves merchants.
 * Answers 403 with code "two_factor_required" so the portal can send the user to set it up.
 */
class EnsureTwoFactorEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user?->two_factor_enabled || ! $user->hasVerifiedPhone() || ! $user->tokenCan('mfa') || $user->tokenCan('*')) {
            return response()->json([
                'message' => 'Enable two-step verification in Settings and sign in again with an SMS code.',
                'code' => 'two_factor_required',
            ], 403);
        }

        return $next($request);
    }
}
