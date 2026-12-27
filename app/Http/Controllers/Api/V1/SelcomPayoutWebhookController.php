<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Services\SuspenseDesk;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\PayoutService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Selcom's payout callback (P3). Selcom does not document how to verify its
 * disbursement callbacks, so the event is only a hint: the payout settles from
 * the rail's status endpoint. Optionally limited to Selcom's addresses.
 */
class SelcomPayoutWebhookController extends Controller
{
    public const PROVIDER = 'selcom_payout';

    public function __invoke(Request $request, PayoutService $payouts, ?string $token = null): JsonResponse
    {
        $connection = $token !== null
            ? ProviderConnection::where('provider', 'selcom')->where('mode', ProviderConnection::OWN)->where('webhook_token', $token)->first()
            : null;
        abort_if($token !== null && ! $connection, 404);
        $connectionId = $connection?->id;

        $allowed = (array) config('nguzopay.payments.selcom.disbursement.callback_ips');
        if ($connection === null && $allowed && ! in_array($request->ip(), $allowed, true)) {
            return response()->json(['message' => 'Access denied.'], 403);
        }

        $data = (array) (json_decode($request->getContent(), true) ?: $request->all());
        $ours = trim((string) ($data['transid'] ?? $data['reference'] ?? ''));
        $selcomRef = trim((string) ($data['selcom_reference'] ?? $data['receipt'] ?? ''));
        $state = strtolower(trim((string) ($data['payment_status'] ?? $data['transaction_status'] ?? '')));

        // Selcom does not send an event id and may retry the same payload, so each
        // callback is stored on its own; the status endpoint is the single source
        // of truth and settles the payout at most once (confirmFromRail is idempotent).
        $event = DB::transaction(fn () => InboundEvent::create([
            'provider' => self::PROVIDER,
            'provider_connection_id' => $connectionId,
            'event_type' => 'payout.'.($state ?: 'unknown'),
            'signature_ok' => false, // unsigned by design; confirmed through the status endpoint
            'payload' => $data,
            'ip_address' => $request->ip(),
        ]));

        $payout = $ours !== ''
            ? Payout::where('rail', 'selcom')->where('provider_connection_id', $connectionId)->where('reference', $ours)->first()
            : null;
        if (! $payout) {
            $item = app(SuspenseDesk::class)->capture('payout_unmatched', $event->provider, 'Payout callback for a payout NguzoPay cannot find.', [
                'provider_reference' => $ours ?: $selcomRef,
            ], $event);
            $event->forceFill(['status' => 'unmatched', 'error' => "No Selcom payout has this reference ({$item->reference}).", 'processed_at' => now()])->save();

            return response()->json(['status' => 'unmatched']);
        }

        try {
            $result = $payouts->confirmFromRail($payout, $selcomRef ?: null);
        } catch (Throwable $e) {
            report($e);
            $result = null;
        }

        $event->forceFill([
            'status' => $result ? 'processed' : 'received',
            'error' => $result ? null : "Waiting for Selcom's status to confirm the outcome.",
            'processed_at' => $result ? now() : null,
        ])->save();

        return response()->json(['status' => $result ?? 'pending']);
    }
}
