<?php

namespace App\Http\Middleware;

use App\Domain\Collections\Billers\AzampayBiller;
use App\Domain\Collections\Billers\StandardBillsResult;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Biller endpoints accept calls only from the caller's agreed addresses (bank VPN,
 * Azampay). A refusal is answered in the caller's own format so its system can read it.
 */
class EnsureBillerSource
{
    /** Callers that must have an address list in production. */
    private const REQUIRE_LIST = ['crdb', 'nmb'];

    public function handle(Request $request, Closure $next, string $biller): Response
    {
        $allowed = (array) config("nguzopay.payments.{$biller}.allowed_ips");

        // Banks call over a VPN from fixed addresses: in production an empty list refuses
        // every call rather than accepting the whole internet (D-035).
        $failClosed = ! $allowed && in_array($biller, self::REQUIRE_LIST, true) && app()->isProduction();
        if ($failClosed) {
            Log::error("Biller {$biller} has no source-IP list; refusing the call.", ['ip' => $request->ip()]);
        }

        if ($failClosed || ($allowed && ! in_array($request->ip(), $allowed, true))) {
            return response()->json(match ($biller) {
                'nmb' => ['body' => (object) [], 'message' => 'Access denied.', 'statusCode' => 649],
                'crdb' => StandardBillsResult::error(StandardBillsResult::INVALID_TOKEN, 'Access denied')->toArray(),
                'azampay_billpay' => AzampayBiller::failure(AzampayBiller::UNAUTHORIZED, 'Access denied.'),
                default => ['message' => 'Access denied.'],
            }, 403);
        }

        return $next($request);
    }
}
