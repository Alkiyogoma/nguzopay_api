<?php

namespace App\Domain\Identity\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MerchantSecurityNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $action, public string $businessId)
    {
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return $notifiable->email && $notifiable->email_verified_at && ! $notifiable->suspended_at ? ['mail'] : [];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject('NguzoPay account activity')
            ->line("Business {$this->businessId} recorded the following action: {$this->action}.")
            ->line('Review this activity in your NguzoPay portal. Contact support immediately if you did not authorize it.');
    }
}
