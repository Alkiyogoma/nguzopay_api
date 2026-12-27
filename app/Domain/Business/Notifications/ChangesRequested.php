<?php

namespace App\Domain\Business\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ChangesRequested extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600];

    public function __construct(
        public readonly string $businessName,
        public readonly string $message,
        public readonly string $url,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Changes needed for {$this->businessName} on NguzoPay")
            ->greeting('Hello,')
            ->line("NguzoPay has asked for changes to {$this->businessName} before it can be approved:")
            ->line($this->message)
            ->action('Open your business', $this->url)
            ->line('Update the details or documents as described, then resubmit for review.');
    }
}
