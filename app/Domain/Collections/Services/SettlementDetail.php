<?php

namespace App\Domain\Collections\Services;

use App\Domain\Collections\Connections\ProviderCatalog;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\Settlement;
use App\Domain\Platform\Models\AuditLog;
use App\Http\Resources\PayoutResource;
use App\Http\Resources\SettlementResource;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * One settlement, opened (P1-2): its totals, the payments it swept by provider, the payout that
 * paid it, and what happened to it in order. The same view serves the merchant and NGUZO; the
 * payout resource hides the full account and rail details from merchants.
 */
class SettlementDetail
{
    private const LABELS = [
        'settlement.created' => 'Settlement created at the cut-off',
        'settlement.covered' => 'Already paid out by a withdrawal',
        'payout.requested' => 'Payout created',
        'payout.name_checked' => 'Recipient name checked',
        'payout.processing' => 'Payout being sent',
        'payout.rail_sending' => 'Sending through the provider',
        'payout.rail_sent' => 'Sent through the provider',
        'payout.rail_refused' => 'Provider refused the payout',
        'payout.reversed_by_rail' => 'Provider reversed the payout',
        'payout.completed' => 'Paid to the settlement account',
        'payout.failed' => 'Payout failed',
        'payout.cancelled' => 'Payout cancelled',
    ];

    public function build(Settlement $settlement, Request $request): array
    {
        $settlement->loadMissing('business', 'payout.requestedBy', 'payout.processedBy');
        $payout = $settlement->payout;

        $base = Payment::where('settlement_id', $settlement->id);
        $breakdown = (clone $base)->groupBy('provider')
            ->selectRaw('provider, count(*) as payments, sum(amount) as gross, sum(provider_fee) as provider_fees, sum(platform_fee) as platform_fees, sum(net_amount) as net')
            ->orderByDesc('gross')->get()
            ->map(fn ($r) => [
                'provider' => $r->provider,
                'label' => ProviderCatalog::get($r->provider)['name'] ?? ['azampay_billpay' => 'Azampay Bill Pay', 'mock' => 'Test network'][$r->provider] ?? $r->provider,
                'payments' => (int) $r->payments,
                'gross' => (int) $r->gross,
                'provider_fees' => (int) $r->provider_fees,
                'platform_fees' => (int) $r->platform_fees,
                'net' => (int) $r->net,
            ])->values();
        $span = (clone $base)->selectRaw('min(paid_at) as first_paid_at, max(paid_at) as last_paid_at')->first();

        $admin = (bool) $request->user()?->is_platform_admin && $request->is('api/v1/admin/*');
        $subjects = array_filter(['settlement' => $settlement->id, 'payout' => $payout?->id]);
        $timeline = AuditLog::with('user:id,name,email,is_platform_admin')
            ->where(function ($q) use ($subjects) {
                foreach ($subjects as $type => $id) {
                    $q->orWhere(fn ($w) => $w->where('subject_type', $type)->where('subject_id', $id));
                }
            })
            ->whereIn('action', array_keys(self::LABELS))
            ->orderBy('id')->limit(50)->get()
            ->map(fn (AuditLog $log) => [
                'at' => $log->created_at->toIso8601String(),
                'action' => $log->action,
                'label' => self::LABELS[$log->action],
                // Merchants see "NguzoPay", never the name of NGUZO's staff.
                'by' => $log->user ? ($admin || ! $log->user->is_platform_admin ? ($log->user->name ?? $log->user->email) : 'NguzoPay') : null,
            ])->values();

        return [
            'data' => (new SettlementResource($settlement))->toArray($request),
            'payout' => $payout ? (new PayoutResource($payout))->toArray($request) : null,
            'breakdown' => $breakdown,
            'window' => [
                'first_paid_at' => $span?->first_paid_at ? Carbon::parse($span->first_paid_at)->toIso8601String() : null,
                'last_paid_at' => $span?->last_paid_at ? Carbon::parse($span->last_paid_at)->toIso8601String() : null,
            ],
            'timeline' => $timeline,
        ];
    }
}
