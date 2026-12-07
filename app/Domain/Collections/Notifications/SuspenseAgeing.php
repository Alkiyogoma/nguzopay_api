<?php

namespace App\Domain\Collections\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Daily note to NGUZO admins: suspense items left open too long (P2-1, D-049). */
class SuspenseAgeing extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600];

    /** @param  list<array{reference: string, kind: string, amount: ?int, age_days: int}>  $items */
    public function __construct(public readonly array $items, public readonly int $heldAmount, public readonly int $days) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->items);
        $mail = (new MailMessage)
            ->subject("{$count} suspense ".($count === 1 ? 'item' : 'items')." open longer than {$this->days} days")
            ->greeting('Exceptions waiting')
            ->line("These items have been open longer than {$this->days} days. Money held in suspense: TZS ".number_format($this->heldAmount).'.');

        foreach (array_slice($this->items, 0, 15) as $i) {
            $mail->line("• {$i['reference']} · {$i['kind']} · ".($i['amount'] ? 'TZS '.number_format($i['amount']) : 'no amount')." · {$i['age_days']} days");
        }
        if ($count > 15) {
            $mail->line('…and '.($count - 15).' more.');
        }

        return $mail->action('Open the exception desk', rtrim((string) config('nguzopay.frontend_url'), '/').'/admin/suspense');
    }
}
