<?php

namespace App\Http\Middleware;

use App\Domain\Collections\Billers\AzampayBiller;
use App\Domain\Collections\Billers\AzampayBillPayAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Azampay Bill Pay authentication: the HS256 JWT on every call and, when the body
 * carries Data, its Hash. Refusals are answered in Azampay's response shape.
 * The reason is kept on the request for the biller call log, never sent back.
 */
class EnsureAzampayBillPay
{
    public function handle(Request $request, Closure $next): Response
    {
        $auth = AzampayBillPayAuth::fromConfig();

        $problem = ! $auth->configured() ? 'not configured' : $auth->tokenProblem($request->bearerToken());
        if ($problem !== null) {
            $request->attributes->set('biller_refusal', 'token: '.$problem);

            return response()->json(AzampayBiller::failure(AzampayBiller::UNAUTHORIZED, 'Unauthorized.'), 401);
        }

        $body = json_decode($request->getContent(), true);
        if (! is_array($body)) {
            return response()->json(AzampayBiller::failure(AzampayBiller::BAD_REQUEST, 'Malformed request.'), 400);
        }

        if (array_key_exists('Data', $body) || array_key_exists('Hash', $body)) {
            if (! is_array($body['Data'] ?? null) || ! $auth->hashMatches($request->getContent(), $body['Hash'] ?? null)) {
                $request->attributes->set('biller_refusal', 'hash mismatch');

                return response()->json(AzampayBiller::failure(AzampayBiller::UNAUTHORIZED, 'Hash verification failed.'), 401);
            }
        }

        return $next($request);
    }
}
