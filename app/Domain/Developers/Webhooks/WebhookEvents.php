<?php

namespace App\Domain\Developers\Webhooks;

/** The events a merchant can subscribe to. Payload shapes are in WebhookPayloads and the API docs. */
final class WebhookEvents
{
    public const ALL = [
        'payment.succeeded' => 'Money arrived (mobile money, bank, control number or a recorded manual payment)',
        'payment.voided' => 'A recorded manual payment was voided',
        'payment_request.failed' => 'A payment request failed (declined, wrong PIN, no funds…)',
        'payment_request.expired' => 'The payer did not confirm in time',
        'payment_request.cancelled' => 'A payment request was cancelled',
        'invoice.created' => 'An invoice was created',
        'invoice.paid' => 'An invoice is fully paid',
        'invoice.voided' => 'An invoice was voided',
        'payout.completed' => 'A withdrawal or settlement payout reached its destination',
        'payout.failed' => 'A withdrawal or settlement payout failed',
    ];

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::ALL);
    }
}
