<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Services\SuspenseDesk;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\PayoutService;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Azampay's disbursement callback (schema "Callback", tag Disbursement). It is not signed,
 * so it is only a hint: the payout is settled from Azampay's status endpoint, never from
 * the callback's own status. Optionally limited to Azampay's addresses.
 */
class DisbursementCallbackController extends Controller
{
    public const PROVIDER = 'azampay_disburse';

    public function __invoke(Request $request, PayoutService $payouts): JsonResponse
    {
        $allowed = (array) config('nguzopay.payments.azampay.disbursement.callback_ips');
        if ($allowed && ! in_array($request->ip(), $allowed, true)) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $data = (array) (json_decode($request->getContent(), true) ?: $request->all());
        $reference = trim((string) ($data['initiatorReferenceId'] ?? ''));
        $pgReference = trim((string) ($data['pgReferenceId'] ?? ''));
        $claimed = strtolower(trim((string) ($data['status'] ?? '')));

        try {
            // Own transaction (a savepoint when nested): on PostgreSQL a failed insert would
            // otherwise abort any surrounding transaction, not just this statement.
            $event = DB::transaction(fn () => InboundEvent::create([
                'provider' => self::PROVIDER,
                'event_key' => $pgReference !== '' || $reference !== '' ? mb_substr(($pgReference ?: $reference).':'.$claimed, 0, 190) : null,
                'event_type' => 'disbursement.'.($claimed ?: 'unknown'),
                'signature_ok' => false, // unsigned by design; confirmed through the status endpoint
                'payload' => $data,
                'ip_address' => $request->ip(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate']);
        }

        $payout = $reference !== '' ? Payout::where('reference', $reference)->where('rail', 'azampay')->first() : null;
        if (! $payout) {
            $item = app(SuspenseDesk::class)->capture('payout_unmatched', $event->provider, 'Payout callback for a payout NguzoPay cannot find.', [
                'provider_reference' => $pgReference ?: $reference,
            ], $event);
            $event->forceFill(['status' => 'unmatched', 'error' => "No Azampay payout has this reference ({$item->reference}).", 'processed_at' => now()])->save();

            return response()->json(['status' => 'unmatched']);
        }

        try {
            $result = $payouts->confirmFromRail($payout, $pgReference ?: null);
        } catch (Throwable $e) {
            report($e);
            $result = null;
        }

        $event->forceFill([
            'status' => $result ? 'processed' : 'received',
            'error' => $result ? null : 'Waiting for Azampay\'s status to confirm the outcome.',
            'processed_at' => $result ? now() : null,
        ])->save();

        return response()->json(['status' => $result ?? 'pending']);
    }
}
