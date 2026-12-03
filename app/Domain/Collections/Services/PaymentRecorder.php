<?php

namespace App\Domain\Collections\Services;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Billing\Services\AllocationService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\Payment;
use App\Domain\Developers\Webhooks\WebhookDispatcher;
use App\Domain\Developers\Webhooks\WebhookPayloads;
use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Notifications\Services\SmsNotifier;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Records money that has arrived, from any channel (mobile-money push or a
 * bank bill payment): payment row with receipt number, fees, allocation,
 * customer credit, ledger entry and audit. Call inside a transaction.
 */
class PaymentRecorder
{
    public function __construct(
        private readonly AllocationService $allocations,
        private readonly FeeCalculator $fees,
        private readonly Ledger $ledger,
        private readonly AuditLogger $audit,
        private readonly WebhookDispatcher $webhooks,
        private readonly SmsNotifier $sms,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  payment columns (provider, provider_reference, amount, …)
     * @param  Invoice|null  $invoice  pay this invoice first
     * @param  bool  $oldestFirst  with no invoice, pay the customer's open invoices oldest first
     */
    public function record(Business $business, ?Customer $customer, array $attributes, ?int $reportedProviderFee, ?Invoice $invoice = null, bool $oldestFirst = false): Payment
    {
        $amount = (int) $attributes['amount'];
        // A manual payment never passed through NguzoPay: no fees, no ledger entry, no settlement.
        $offPlatform = ($attributes['provider'] ?? null) === Payment::MANUAL;
        // Paid into the business's own provider account (D-043): the money never reaches NguzoPay.
        // The provider's fee is the business's own cost; NguzoPay's fee is owed and billed monthly.
        $ownAccount = ! $offPlatform && ! empty($attributes['own_account']);
        $providerFee = $offPlatform ? 0 : ($reportedProviderFee ?? ($ownAccount ? 0 : $this->fees->estimatedProviderFee($attributes['provider'], $amount)));
        $split = match (true) {
            $offPlatform => ['provider_fee' => 0, 'platform_fee' => 0, 'net' => $amount],
            $ownAccount => [
                'provider_fee' => min($providerFee, $amount),
                'platform_fee' => $this->fees->platformFee($business, $amount, $attributes['provider'] ?? null, $attributes['channel'] ?? null, RateCard::OWN),
                'net' => $amount - min($providerFee, $amount),
            ],
            default => $this->fees->split($business, $amount, $providerFee, $attributes['provider'] ?? null, $attributes['channel'] ?? null),
        };

        $payment = Payment::create($attributes + [
            'business_id' => $business->id,
            'customer_id' => $customer?->id,
            'receipt_number' => $this->receiptNumber(),
            'provider_fee' => $split['provider_fee'],
            'provider_fee_estimated' => ! $offPlatform && ! $ownAccount && $reportedProviderFee === null,
            'own_account' => $ownAccount,
            'platform_fee' => $split['platform_fee'],
            'net_amount' => $split['net'],
            'status' => 'succeeded',
            'paid_at' => $attributes['paid_at'] ?? now(),
        ]);

        // Pay the invoice (or the oldest invoices) first; anything left is customer credit (plan §2.4).
        $allocated = 0;
        $targets = $invoice ? collect([$invoice]) : ($oldestFirst && $customer ? $this->openInvoices($customer) : collect());
        foreach ($targets as $target) {
            if ($allocated >= $amount) {
                break;
            }
            $allocated += $this->allocations->allocate($target, $amount - $allocated, 'payment', $payment);
        }

        $credited = $amount - $allocated;
        if ($credited > 0 && $customer) {
            Customer::whereKey($customer->id)->increment('credit_balance', $credited);
        }
        $payment->forceFill(['allocated_amount' => $allocated, 'credited_amount' => $credited])->save();

        // NguzoPay's books: the provider holds gross − its fee; we owe the merchant the net; the rest is our fee.
        if ($ownAccount) {
            if ($split['platform_fee'] > 0) {
                // Only NguzoPay's fee is NguzoPay's business: the business owes it until the monthly statement is paid.
                $this->ledger->post('payment.own_fee', $payment, [
                    [$this->ledger->account("fee_receivable:{$business->id}", AccountType::Asset, $business->id), $split['platform_fee'], 0],
                    [$this->ledger->feeRevenue(), 0, $split['platform_fee']],
                ], "Fee on own-account payment {$payment->id}");
            }
        } elseif (! $offPlatform) {
            $this->ledger->post('payment.captured', $payment, [
                [$this->ledger->providerClearing($attributes['provider']), $amount - $split['provider_fee'], 0],
                [$this->ledger->merchantPayable($business), 0, $split['net']],
                [$this->ledger->feeRevenue(), 0, $split['platform_fee']],
            ], "Payment {$payment->id}");
        }

        $this->audit->record('payment.received', $payment, array_filter([
            'amount' => $amount,
            'provider' => $attributes['provider'],
            'receipt' => $payment->receipt_number,
            'invoice' => $invoice?->number,
            'credited' => $credited ?: null,
        ]), business: $business);

        // Tell the merchant's systems and the payer. Neither may undo a recorded payment.
        try {
            $this->webhooks->emit($business->id, 'payment.succeeded', WebhookPayloads::payment($payment));
            $this->sms->receipt($payment);
        } catch (Throwable $e) {
            report($e);
        }

        return $payment;
    }

    /** @return Collection<int, Invoice> */
    private function openInvoices(Customer $customer)
    {
        return Invoice::where('customer_id', $customer->id)
            ->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid])
            ->orderByRaw('due_date is null')->orderBy('due_date')->orderBy('created_at')
            ->get();
    }

    /** 16 digits, unique: yymmdd + 10 random digits. Numeric so banks and SMS show it cleanly. */
    private function receiptNumber(): string
    {
        do {
            $number = now()->format('ymd').str_pad((string) random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
        } while (Payment::where('receipt_number', $number)->exists());

        return $number;
    }
}
