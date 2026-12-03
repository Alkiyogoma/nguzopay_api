<?php

namespace App\Domain\Developers\Jobs;

use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Webhooks\WebhookSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * One attempt of one webhook delivery. Retries are not queue retries: the delivery row
 * holds next_attempt_at and `nguzopay:webhooks:retry` (every minute) picks it up again,
 * so restarts and deploys never lose a retry.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $deliveryId)
    {
        $this->onQueue('webhooks');
    }

    public function handle(WebhookSender $sender): void
    {
        // Two workers must never send the same attempt.
        $lock = Cache::lock("webhook-delivery:{$this->deliveryId}", 60);
        if (! $lock->get()) {
            return;
        }

        try {
            $delivery = WebhookDelivery::find($this->deliveryId);
            if (! $delivery || $delivery->status !== 'pending' || ($delivery->next_attempt_at && $delivery->next_attempt_at->isFuture())) {
                return;
            }
            $sender->attempt($delivery);
        } finally {
            $lock->release();
        }
    }
}
