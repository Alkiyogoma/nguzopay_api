<?php

namespace App\Domain\Billing\Notifications;

use App\Domain\Billing\Models\FeeStatement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The monthly bill for NguzoPay's fees on own provider accounts (D-045), or its due-date reminder. */
class FeeStatementIssued extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [30, 120, 600];

    public function __construct(public readonly string $statementId, public readonly bool $reminder = false) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $s = FeeStatement::with('business', 'invoice.controlNumber')->findOrFail($this->statementId);
        $tzs = fn (int $v) => 'TZS '.number_format($v);
        $due = $s->due_date->format('j F Y');
        $payTo = config('nguzopay.billing.pay_to');

        $mail = (new MailMessage)
            ->subject(($this->reminder ? 'Reminder: ' : '')."NguzoPay bill {$s->period_start->format('F Y')}: {$tzs($s->total)}, due {$due}")
            ->greeting($this->reminder ? 'Your NguzoPay bill is due today.' : "Your NguzoPay bill for {$s->period_start->format('F Y')}")
            ->line("Business: {$s->business->displayName()} ({$s->business->code})")
            ->line("Payments on your own accounts: {$s->payments_count} ({$tzs($s->payments_amount)}), fee {$tzs($s->payment_fees)}")
            ->line("Payouts from your own accounts: {$s->payouts_count}, fee {$tzs($s->payout_fees)}")
            ->line("**Total due: {$tzs($s->total)}, by {$due}.**")
            ->line("Reference: {$s->number}");

        if ($control = $s->invoice?->controlNumber?->number) {
            $mail->line("Control number (CRDB, NMB or mobile money): {$control}");
        }
        if ($payTo) {
            $mail->line("Or pay by transfer to: {$payTo}");
        }

        return $mail
            ->action($s->invoice ? 'Pay now' : 'View statement', $s->invoice ? $s->invoice->publicUrl() : rtrim((string) config('nguzopay.frontend_url'), '/')."/b/{$s->business_id}/providers?tab=statements")
            ->line('Questions: '.config('nguzopay.billing.email'));
    }
}
