<?php

namespace App\Domain\Platform\Notifications;

use App\Domain\Platform\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent to the person who opened the ticket when NGUZO replies. */
class SupportTicketAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $ticketId) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $t = SupportTicket::findOrFail($this->ticketId);
        $portal = rtrim((string) config('nguzopay.frontend_url'), '/');

        return (new MailMessage)
            ->subject("Re: {$t->number} {$t->subject}")
            ->greeting('Here is our reply.')
            ->line("Reference: **{$t->number}**")
            ->line('Our reply:')
            ->line($t->reply ?? '')
            ->action('Open in NguzoPay', $portal.'/support')
            ->line('If this did not answer your question, reply from the portal and we will take another look.');
    }
}
