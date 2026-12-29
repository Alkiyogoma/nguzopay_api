<?php

namespace App\Domain\Platform\Notifications;

use App\Domain\Platform\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Sent when NGUZO closes a ticket (either after a reply or after a timeout). */
class SupportTicketClosed extends Notification implements ShouldQueue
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
            ->subject("Closed: {$t->number} {$t->subject}")
            ->greeting('This ticket is now closed.')
            ->line("Reference: **{$t->number}**")
            ->line('If something comes up on the same subject, please open a new message — it helps us keep the history clear.')
            ->action('Open NguzoPay', $portal.'/support');
    }
}
