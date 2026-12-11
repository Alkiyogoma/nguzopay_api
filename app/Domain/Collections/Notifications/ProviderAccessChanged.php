<?php

namespace App\Domain\Collections\Notifications;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderCatalog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** NGUZO switched a provider off for a business, or back on (P1-1). */
class ProviderAccessChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600];

    public function __construct(
        public readonly string $businessId,
        public readonly string $provider,
        public readonly bool $blocked,
        public readonly ?string $reason = null,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $business = Business::withTrashed()->findOrFail($this->businessId);
        $name = ProviderCatalog::get($this->provider)['name'] ?? $this->provider;
        $url = rtrim((string) config('nguzopay.frontend_url'), '/')."/b/{$business->id}/providers";

        $mail = (new MailMessage)->line("Business: {$business->displayName()} ({$business->code})");

        if ($this->blocked) {
            return $mail
                ->subject("NguzoPay switched off {$name} for {$business->displayName()}")
                ->greeting("{$name} is switched off")
                ->line("NguzoPay switched off {$name} for your business. New payments and payouts through {$name} are refused until it is switched back on. Payments already received are not affected.")
                ->line('Reason: '.($this->reason ?? '—'))
                ->action('Payment providers', $url)
                ->line('Questions: '.config('nguzopay.billing.email'));
        }

        return $mail
            ->subject("{$name} is back on for {$business->displayName()}")
            ->greeting("{$name} is back on")
            ->line("NguzoPay switched {$name} back on. Your own setting for it applies again.")
            ->action('Payment providers', $url);
    }
}
