<?php

namespace App\Domain\Platform\Notifications;

use App\Domain\Platform\Models\SupportTicket;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to NGUZO support when a merchant opens a ticket, and (as a confirmation) to the sender.
 * `audience` picks which copy the recipient sees.
 */
class SupportTicketOpened extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $ticketId,
        public readonly string $audience = 'support', // "support" | "sender"
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $t = SupportTicket::with('business', 'user')->findOrFail($this->ticketId);

        if ($this->audience === 'sender') {
            return (new MailMessage)
                ->subject("We've got your message ({$t->number})")
                ->greeting('Thanks for writing in.')
                ->line("We've received your message and will reply to **{$t->reply_email}** within one working day.")
                ->line("Reference: **{$t->number}**")
                ->line('What you sent:')
                ->line("> {$t->subject}")
                ->line($t->message);
        }

        return (new MailMessage)
            ->subject("[{$t->category}] {$t->number}: {$t->subject}")
            ->greeting('New support ticket')
            ->line("From: {$t->user->name} <{$t->reply_email}>".($t->reply_phone ? " · {$t->reply_phone}" : ''))
            ->line('Business: '.($t->business ? "{$t->business->displayName()} ({$t->business->code})" : '—'))
            ->line("Category: {$t->category}".($t->priority === 'high' ? ' · priority: high' : ''))
            ->line("Reference: {$t->number}")
            ->line('Message:')
            ->line($t->message);
    }
}
