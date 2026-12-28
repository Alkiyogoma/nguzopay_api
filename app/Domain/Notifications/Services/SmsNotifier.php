<?php

namespace App\Domain\Notifications\Services;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\Payment;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Notifications\Jobs\SendSms;
use App\Domain\Notifications\Models\SmsMessage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Payment receipts and invoices by SMS (D-040), from the business's approved sender ID
 * or NGUZOPAY. Swahili or English per business. Each message links to the public
 * receipt or invoice page (D-030). Queued after commit on the "sms" queue.
 */
class SmsNotifier
{
    /**
     * Automatic receipt after a payment, when the business has receipts on.
     *
     * `sync: true` runs the send inline (used by the "Text receipt" button on
     * the admin receipt drawer) so the operator sees the real delivery result
     * instead of a queued-but-silently-failing toast.
     */
    public function receipt(Payment $payment, bool $force = false, bool $sync = false): ?SmsMessage
    {
        $payment->loadMissing('business', 'customer', 'allocations.invoice');
        $business = $payment->business;

        if ((! $force && ! $business->sms_receipts) || $payment->status !== 'succeeded') {
            return null;
        }
        $phone = PhoneNumber::tryNormalize($payment->customer?->phone) ?? PhoneNumber::tryNormalize($payment->payer_phone);
        if (! $phone) {
            return $force ? throw ValidationException::withMessages(['phone' => 'This payment has no phone number to send a receipt to.']) : null;
        }

        $sw = $business->sms_language === 'sw';
        $name = $payment->customer?->name;
        $invoice = $payment->allocations->first()?->invoice;
        $parts = [
            $this->brand($business).': '.($sw ? 'Tumepokea malipo ' : 'Payment received ').$this->tzs($payment->amount)
                .($name ? ($sw ? ' kutoka kwa ' : ' from ').Str::limit($name, 30, '') : '').'.',
            ($sw ? 'Risiti ' : 'Receipt ').$payment->receipt_number.'.',
        ];
        if ($invoice) {
            $parts[] = ($sw ? 'Salio '.$invoice->number.': ' : $invoice->number.' balance: ').$this->tzs($invoice->balance()).'.';
        }
        $parts[] = ($sw ? 'Hakiki: ' : 'Verify: ').$payment->publicUrl();

        return $this->queue($business, 'receipt', $payment, $phone, implode(' ', $parts), sync: $sync);
    }

    /** An invoice with its control number and link. */
    public function invoice(Invoice $invoice): SmsMessage
    {
        $invoice->loadMissing('business', 'customer', 'controlNumber');
        $business = $invoice->business;

        if (! $invoice->status->acceptsPayment()) {
            throw ValidationException::withMessages(['invoice' => 'Only open invoices can be sent.']);
        }
        $phone = PhoneNumber::tryNormalize($invoice->customer?->phone);
        if (! $phone) {
            throw ValidationException::withMessages(['phone' => 'Add a phone number to this customer first.']);
        }

        $sw = $business->sms_language === 'sw';
        $parts = [
            $this->brand($business).': '.($sw ? 'Ankara ' : 'Invoice ').$invoice->number
                .($sw ? ' ya ' : ' for ').Str::limit($invoice->customer->name, 30, '').', '.$this->tzs($invoice->balance())
                .($invoice->due_date ? ($sw ? ', mwisho ' : ', due ').$invoice->due_date->format('d/m/Y') : '').'.',
        ];
        if ($invoice->controlNumber) {
            $parts[] = ($sw ? 'Lipa kwa namba ya malipo ' : 'Pay with control number ').$invoice->controlNumber->number.'.';
        }
        $parts[] = ($sw ? 'Maelezo: ' : 'Details: ').$invoice->publicUrl();

        return $this->queue($business, 'invoice', $invoice, $phone, implode(' ', $parts));
    }

    /** Invoices by SMS without failing the caller when a customer has no phone. */
    public function invoiceIfPossible(Invoice $invoice): ?SmsMessage
    {
        try {
            return $this->invoice($invoice);
        } catch (ValidationException) {
            return null;
        }
    }

    private function queue(Business $business, string $purpose, Model $subject, string $phone, string $body, bool $sync = false): SmsMessage
    {
        $sender = $business->smsSenderId();
        $message = SmsMessage::create([
            'business_id' => $business->id,
            'purpose' => $purpose,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'sender_id' => $sender,
            'to' => $phone,
            'body' => $body,
            'segments' => SmsMessage::segments($body),
            'status' => 'queued',
        ]);

        if ($sync) {
            SendSms::dispatchSync($sender, [$phone], $body, "business_{$purpose}", $message->id);

            return $message->refresh();
        }

        SendSms::dispatch($sender, [$phone], $body, "business_{$purpose}", $message->id)->afterCommit();

        return $message;
    }

    private function brand(Business $business): string
    {
        return Str::limit($business->displayName(), 30, '');
    }

    private function tzs(int $amount): string
    {
        return 'TZS '.number_format($amount);
    }
}
