<?php

namespace App\Domain\Developers\Webhooks;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Payouts\Models\Payout;

/**
 * Status changes that become webhook events, wherever in the code they happen.
 * payment.succeeded and invoice.created are emitted by PaymentRecorder and
 * InvoiceService, once allocations and control numbers exist.
 */
class WebhookTriggers
{
    public static function register(): void
    {
        $emit = fn (string $businessId, string $type, array $data) => app(WebhookDispatcher::class)->emit($businessId, $type, $data);

        PaymentIntent::updated(function (PaymentIntent $i) use ($emit) {
            if (! $i->wasChanged('status')) {
                return;
            }
            $type = match ($i->status) {
                IntentStatus::Failed => 'payment_request.failed',
                IntentStatus::Expired => 'payment_request.expired',
                IntentStatus::Cancelled => 'payment_request.cancelled',
                default => null,
            };
            if ($type) {
                $emit($i->business_id, $type, WebhookPayloads::paymentRequest($i));
            }
        });

        Invoice::updated(function (Invoice $inv) use ($emit) {
            if (! $inv->wasChanged('status')) {
                return;
            }
            $type = match ($inv->status) {
                InvoiceStatus::Paid => 'invoice.paid',
                InvoiceStatus::Void => 'invoice.voided',
                default => null,
            };
            if ($type) {
                $emit($inv->business_id, $type, WebhookPayloads::invoice($inv));
            }
        });

        Payment::updated(function (Payment $p) use ($emit) {
            if ($p->wasChanged('status') && $p->status === 'voided') {
                $emit($p->business_id, 'payment.voided', WebhookPayloads::payment($p));
            }
        });

        Payout::updated(function (Payout $p) use ($emit) {
            if ($p->wasChanged('status') && in_array($p->status, ['completed', 'failed'], true)) {
                $emit($p->business_id, 'payout.'.$p->status, WebhookPayloads::payout($p));
            }
        });
    }
}
