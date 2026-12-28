<?php

namespace App\Domain\Developers\Webhooks;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Payouts\Models\Payout;

/**
 * The `data` object of each event. This is a public contract: add fields, never
 * rename or remove them. Amounts are whole TZS.
 */
class WebhookPayloads
{
    public static function payment(Payment $p): array
    {
        $p->loadMissing('customer', 'allocations.invoice', 'intent');

        return [
            'object' => 'payment',
            'id' => $p->id,
            'receipt_number' => $p->receipt_number,
            'status' => $p->status,
            'amount' => $p->amount,
            'currency' => 'TZS',
            'provider' => $p->provider,
            'channel' => $p->channel,
            'operator' => $p->operator?->value,
            'payer_phone' => $p->payer_phone,
            'provider_reference' => $p->provider_reference,
            'provider_fee' => $p->provider_fee,
            'platform_fee' => $p->platform_fee,
            'net_amount' => $p->net_amount,
            'allocated_amount' => $p->allocated_amount,
            'credited_amount' => $p->credited_amount,
            'paid_at' => $p->paid_at?->toIso8601String(),
            'payment_request_id' => $p->payment_intent_id,
            // Deprecated alias kept so earlier integrators (DarSMS ≤ Dec 2026)
            // keep resolving callbacks. Public contract: add fields, never
            // rename. New consumers should read `payment_request_id`.
            'payment_intent_id' => $p->payment_intent_id,
            'customer' => $p->customer ? self::customer($p->customer) : null,
            'invoices' => $p->allocations->map(fn ($a) => [
                'id' => $a->invoice_id,
                'number' => $a->invoice?->number,
                'amount' => (int) $a->amount,
            ])->values()->all(),
            'metadata' => $p->intent?->metadata ?? (object) [],
        ];
    }

    public static function paymentRequest(PaymentIntent $i): array
    {
        $i->loadMissing('customer');

        return [
            'object' => 'payment_request',
            'id' => $i->id,
            'status' => $i->status->value,
            'amount' => $i->amount,
            'currency' => 'TZS',
            'channel' => $i->channel,
            'operator' => $i->operator?->value,
            'payer_phone' => $i->payer_phone,
            'invoice_id' => $i->invoice_id,
            'failure_reason' => $i->failure_reason,
            'idempotency_key' => $i->idempotency_key,
            'customer' => $i->customer ? self::customer($i->customer) : null,
            'metadata' => $i->metadata ?? (object) [],
            'created_at' => $i->created_at?->toIso8601String(),
        ];
    }

    public static function invoice(Invoice $inv): array
    {
        $inv->loadMissing('customer', 'controlNumber');

        return [
            'object' => 'invoice',
            'id' => $inv->id,
            'number' => $inv->number,
            'status' => $inv->status->value,
            'amount_due' => $inv->amount_due,
            'amount_paid' => $inv->amount_paid,
            'balance' => $inv->balance(),
            'currency' => 'TZS',
            'due_date' => $inv->due_date?->toDateString(),
            'control_number' => $inv->controlNumber?->number,
            'external_reference' => $inv->external_reference,
            'customer' => $inv->customer ? self::customer($inv->customer) : null,
        ];
    }

    public static function payout(Payout $p): array
    {
        return [
            'object' => 'payout',
            'id' => $p->id,
            'reference' => $p->reference,
            'kind' => $p->kind,
            'status' => $p->status,
            'amount' => $p->amount,
            'fee' => $p->fee,
            'currency' => 'TZS',
            'channel' => $p->channel,
            'external_reference' => $p->external_reference,
            'failure_reason' => $p->failure_reason,
            'processed_at' => $p->processed_at?->toIso8601String(),
        ];
    }

    private static function customer($c): array
    {
        return ['id' => $c->id, 'name' => $c->name, 'reference' => $c->reference, 'phone' => $c->phone];
    }
}
