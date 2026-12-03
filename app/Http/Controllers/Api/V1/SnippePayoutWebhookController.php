<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Providers\InvalidNotification;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Collections\Providers\SnippeProvider;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\PayoutService;
use App\Http\Controllers\Controller;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Snippe payout events (payout.completed | payout.failed | payout.reversed, D-042).
 * Signed like collection webhooks. Even so, the payout settles only from Snippe's
 * status endpoint, so a replayed or reordered event can never book money by itself.
 * Also reached from /webhooks/snippe when Snippe sends a payout event there.
 */
class SnippePayoutWebhookController extends Controller
{
    public const PROVIDER = 'snippe_payout';

    public function __invoke(Request $request, SnippeProvider $snippe, PayoutService $payouts): JsonResponse
    {
        try {
            $body = $snippe->verifiedBody($request);
        } catch (InvalidNotification $e) {
            DB::transaction(fn () => InboundEvent::create([
                'provider' => self::PROVIDER,
                'event_type' => 'rejected',
                'signature_ok' => false,
                'status' => 'rejected',
                'error' => mb_substr($e->getMessage(), 0, 255),
                'payload' => ['headers' => array_intersect_key($request->headers->all(), array_flip(['x-webhook-event', 'x-webhook-timestamp']))],
                'ip_address' => $request->ip(),
                'processed_at' => now(),
            ]));

            return response()->json(['status' => 'rejected'], 401);
        }

        $type = (string) ($body['type'] ?? $body['event'] ?? $request->header('X-Webhook-Event', ''));
        $data = (array) ($body['data'] ?? $body);
        $snippeRef = trim((string) ($data['reference'] ?? ''));
        $ours = trim((string) ($data['metadata']['payout_reference'] ?? ''));

        try {
            $event = DB::transaction(fn () => InboundEvent::create([
                'provider' => self::PROVIDER,
                'event_key' => mb_substr((string) ($body['id'] ?? ($snippeRef.':'.$type)), 0, 190),
                'event_type' => mb_substr($type ?: 'payout.unknown', 0, 60),
                'signature_ok' => true,
                'payload' => $body,
                'ip_address' => $request->ip(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return response()->json(['status' => 'duplicate']);
        }

        // Snippe's reference binds the event; our reference in metadata is only a hint for unclear sends.
        $payout = $snippeRef !== '' ? Payout::where('rail', 'snippe')->where('provider_reference', $snippeRef)->first() : null;
        $payout ??= $ours !== '' ? Payout::where('rail', 'snippe')->where('reference', $ours)->whereNull('provider_reference')->first() : null;

        if (! $payout) {
            $event->forceFill(['status' => 'unmatched', 'error' => 'No Snippe payout has this reference.', 'processed_at' => now()])->save();

            return response()->json(['status' => 'unmatched']);
        }

        try {
            $result = $payouts->confirmFromRail($payout, $snippeRef ?: null);
        } catch (Throwable $e) {
            report($e);
            $result = null;
        }

        $payout->refresh();
        $event->forceFill([
            'status' => $result || $payout->rail_state === 'reversed' ? 'processed' : 'received',
            'error' => $result || $payout->rail_state === 'reversed' ? null : "Waiting for Snippe's status to confirm the outcome.",
            'processed_at' => $result ? now() : null,
        ])->save();

        return response()->json(['status' => $result ?? 'pending']);
    }

    /** True when a request to /webhooks/snippe is really a payout event. */
    public static function isPayoutEvent(Request $request, ProviderRegistry $providers): bool
    {
        $type = (string) ($request->json('type') ?? $request->json('event') ?? $request->header('X-Webhook-Event', ''));

        return str_starts_with($type, 'payout.') && $providers->isEnabled('snippe');
    }
}
