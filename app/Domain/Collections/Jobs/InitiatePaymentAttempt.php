<?php

namespace App\Domain\Collections\Jobs;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Collections\Services\AttemptOutcome;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one push to the provider. Runs once: a second send could charge the
 * payer twice, so ambiguous outcomes wait for the webhook or the expiry instead.
 */
class InitiatePaymentAttempt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $attemptId)
    {
        $this->onQueue('payments');
    }

    public function handle(ProviderRegistry $providers, AttemptOutcome $outcomes): void
    {
        $attempt = PaymentAttempt::with('intent.customer', 'intent.business')->find($this->attemptId);

        // Bank checkouts are sent during the payer's request (their one-time code is never queued).
        if (! $attempt || $attempt->status !== IntentStatus::Pending || ! $attempt->intent->status->isOpen() || $attempt->intent->channel === 'bank') {
            return;
        }

        $result = $providers->get($attempt->provider)->initiate($attempt, $attempt->intent);

        $outcomes->apply($attempt, $result);
    }
}
