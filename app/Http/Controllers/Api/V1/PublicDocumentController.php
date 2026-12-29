<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Billers\AzampayBillPayAuth;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Collections\Models\PaymentLink;
use App\Domain\Collections\Services\PaymentIntentService;
use App\Domain\Collections\Services\PaymentLinkService;
use App\Exceptions\ActionFailed;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * What the QR code on a printed invoice or receipt opens. Anyone with the link
 * sees that one document: no session, no ids, nothing else about the customer
 * (no phone or email) or the business's other records.
 */
class PublicDocumentController extends Controller
{
    public function invoice(string $token): JsonResponse
    {
        $invoice = Invoice::where('public_token', $token)
            ->with('business', 'customer.accountNumber', 'lines', 'installments', 'controlNumber', 'allocations.payment')
            ->firstOrFail();

        $open = in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid], true);

        return response()->json(['data' => [
            'business' => $this->business($invoice->business),
            'invoice' => [
                'number' => $invoice->number,
                'description' => $invoice->description,
                'status' => $invoice->status->value,
                'overdue' => $invoice->isOverdue(),
                'currency' => $invoice->currency,
                'amount_due' => $invoice->amount_due,
                'amount_paid' => $invoice->amount_paid,
                'balance' => $invoice->balance(),
                'allow_partial' => $invoice->allow_partial,
                'min_amount' => $invoice->min_amount,
                'minimum_payment' => $open ? $invoice->minimumPayment() : 0,
                'due_date' => $invoice->due_date?->toDateString(),
                'created_at' => $invoice->created_at?->toIso8601String(),
                'void_reason' => $invoice->status === InvoiceStatus::Void ? $invoice->void_reason : null,
                // Banks where the payer can use the control number (the business's choice, D-043).
                'banks' => $banks = $invoice->business ? $this->banksFor($invoice) : [],
                'control_number' => $banks !== [] || ! $this->banksSwitchedOff($invoice) ? $invoice->controlNumber?->number : null,
                'bank_checkout' => $open && $this->bankCheckoutOpen($invoice, app(PaymentIntentService::class)),
                // Payers can use the control number on Azampay channels (AzamPesa, agents) once Bill Pay is live (D-031).
                'azampay_bill_pay' => $open && AzampayBillPayAuth::fromConfig()->configured(),
                'customer' => ['name' => $invoice->customer?->name, 'reference' => $invoice->customer?->reference],
                'lines' => $invoice->lines->map(fn ($l) => ['description' => $l->description, 'quantity' => $l->quantity, 'unit_amount' => $l->unit_amount, 'amount' => $l->amount]),
                'installments' => $invoice->installments->map(fn ($i) => [
                    'sequence' => $i->sequence, 'due_date' => $i->due_date?->toDateString(), 'amount' => $i->amount, 'amount_paid' => $i->amount_paid, 'status' => $i->status(),
                ]),
                // Only payments that still count; each links to its own public receipt.
                'payments' => $invoice->allocations
                    ->filter(fn ($a) => $a->payment && $a->payment->status === 'succeeded')
                    ->groupBy('payment_id') // one row per payment, even across instalments
                    ->map(fn ($group) => [
                        'amount' => (int) $group->sum('amount'),
                        'paid_at' => $group->first()->payment->paid_at?->toIso8601String(),
                        'receipt_number' => $group->first()->payment->receipt_number,
                        'receipt_url' => $group->first()->payment->receipt_number ? $group->first()->payment->publicUrl() : null,
                    ])->sortBy('paid_at')->values(),
                'public_url' => $invoice->publicUrl(),
            ],
            'checked_at' => now()->toIso8601String(),
        ]]);
    }

    /**
     * The payer pays this invoice from their CRDB/NMB account, with the one-time code
     * from their bank's USSD menu. Only this invoice, only its customer, at least its minimum.
     */
    public function payInvoiceByBank(Request $request, string $token, PaymentIntentService $intents): JsonResponse
    {
        $invoice = Invoice::where('public_token', $token)->with('business')->firstOrFail();
        if (! $this->bankCheckoutOpen($invoice, $intents)) {
            throw ValidationException::withMessages(['bank' => 'This invoice cannot be paid from a bank account here.']);
        }

        $data = $request->validate(['amount' => ['required', 'integer', 'min:1']]);
        $data['phone'] = $this->phone($request);
        $data['invoice_id'] = $invoice->id;
        $data['description'] = "Invoice {$invoice->number} (paid from the invoice page)";
        $data['metadata'] = ['source' => 'invoice_page'];
        $checkout = $this->bankCheckout($request);

        $intent = $intents->createBankCheckout($invoice->business, $data, $checkout);
        if ($intent->status === IntentStatus::Failed) {
            throw new ActionFailed($intent->failure_reason ?: 'The bank declined the payment.', 'payment_failed', $this->publicIntent($intent));
        }

        return response()->json(['data' => $this->publicIntent($intent)], 201);
    }

    /** Status of a bank payment started from this invoice's page (the page polls it). */
    public function invoicePayment(string $token, string $intent): JsonResponse
    {
        $invoice = Invoice::where('public_token', $token)->firstOrFail();
        $intent = PaymentIntent::where('invoice_id', $invoice->id)->where('channel', 'bank')->where('metadata->source', 'invoice_page')->findOrFail($intent);

        return response()->json(['data' => $this->publicIntent($intent)]);
    }

    private function publicIntent(PaymentIntent $intent): array
    {
        $intent->loadMissing('payment');

        return [
            'id' => $intent->id,
            'status' => $intent->status->value,
            'amount' => $intent->amount,
            'bank' => $intent->bankName(),
            'account' => $intent->payer_account,
            'failure_reason' => $intent->status->value === 'failed' ? $intent->failure_reason : null,
            'receipt_url' => $intent->payment?->receipt_number ? $intent->payment->publicUrl() : null,
        ];
    }

    /** @return list<string> banks where this business takes its control numbers */
    private function banksFor(Invoice $invoice): array
    {
        return array_values(array_filter(['crdb', 'nmb'], fn ($b) => app(ProviderAccounts::class)->uses($invoice->business, $b)));
    }

    /** The business itself switched every bank off: its control number is not payable anywhere. */
    private function banksSwitchedOff(Invoice $invoice): bool
    {
        $saved = $invoice->business ? app(ProviderAccounts::class)->saved($invoice->business) : collect();

        return collect(['crdb', 'nmb'])->every(fn ($b) => $saved->has($b) && ! $saved[$b]->enabled);
    }

    private function bankCheckoutOpen(Invoice $invoice, PaymentIntentService $intents): bool
    {
        return in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid], true)
            && $invoice->business?->canCollect()
            && $intents->bankProvider($invoice->business) !== null;
    }

    /** The hosted payment-link page: who it's for, what it asks of the payer, whether it is open. */
    public function paymentLink(string $slug): JsonResponse
    {
        $link = PaymentLink::where('slug', $slug)->with('business')->firstOrFail();
        if ($link->status === PaymentLink::STATUS_ARCHIVED) {
            abort(404);
        }

        return response()->json(['data' => [
            'business' => $this->business($link->business),
            'link' => [
                'slug' => $link->slug,
                'title' => $link->title ?: $link->name,
                'description' => $link->description,
                'mode' => $link->mode,
                'amount' => $link->amount,
                'min_amount' => $link->min_amount,
                'max_amount' => $link->max_amount,
                'currency' => $link->currency,
                'collect_name' => $link->collect_name,
                'collect_email' => $link->collect_email,
                'collect_phone' => $link->collect_phone,
                'reference_label' => $link->reference_label,
                'reference_required' => $link->reference_required,
                'success_message' => $link->success_message,
                'success_url' => $link->success_url,
                'active' => $link->isActive(),
                'inactive_reason' => $link->inactiveReason(),
            ],
            'checked_at' => now()->toIso8601String(),
        ]]);
    }

    /** The payer submitted the hosted page: create the one-off invoice and send them to it. */
    public function payPaymentLink(Request $request, string $slug, PaymentLinkService $service): JsonResponse
    {
        $link = PaymentLink::where('slug', $slug)->firstOrFail();

        $data = $request->validate([
            'amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $invoice = $service->redeem($link, $data);

        return response()->json(['data' => [
            'invoice_url' => $invoice->publicUrl(),
            'invoice_number' => $invoice->number,
            'amount' => $invoice->amount_due,
        ]], 201);
    }

    public function receipt(string $token): JsonResponse
    {
        $payment = Payment::where('public_token', $token)->whereNotNull('receipt_number')
            ->with('business', 'customer', 'allocations.invoice')
            ->firstOrFail();

        return response()->json(['data' => [
            'business' => $this->business($payment->business),
            'receipt' => [
                'receipt_number' => $payment->receipt_number,
                'status' => $payment->status,                // succeeded | voided
                'amount' => $payment->amount,
                'credited_amount' => $payment->credited_amount,
                'paid_at' => $payment->paid_at?->toIso8601String(),
                'method' => $payment->isManual()
                    ? (Payment::METHODS[$payment->channel] ?? 'Recorded payment')
                    : match (true) {
                        $payment->channel === 'bank' => ($payment->details['bank'] ?? strtoupper($payment->provider)).' Bank',
                        $payment->provider === 'azampay_billpay' => 'Azampay Bill Pay',
                        default => $payment->operator?->label() ?? 'Mobile money',
                    },
                'reference' => $payment->isManual() ? ($payment->details['reference'] ?? null) : $payment->provider_reference,
                'customer' => ['name' => $payment->customer?->name ?? $payment->payer_name],
                // One line per invoice, even when the payment covered several of its instalments.
                'invoices' => $payment->allocations->filter(fn ($a) => $a->invoice)->groupBy('invoice_id')->map(fn ($group) => [
                    'number' => $group->first()->invoice->number,
                    'amount' => (int) $group->sum('amount'),
                    'invoice_total' => $group->first()->invoice->amount_due,
                    'balance_now' => $group->first()->invoice->balance(),
                    'status' => $group->first()->invoice->status->value,
                    'url' => $group->first()->invoice->publicUrl(),
                ])->values(),
                'void_reason' => $payment->status === 'voided' ? ($payment->details['void_reason'] ?? null) : null,
            ],
            'checked_at' => now()->toIso8601String(),
        ]]);
    }

    /** The letterhead: what the printed document already shows. */
    private function business(Business $b): array
    {
        return [
            'display_name' => $b->displayName(),
            'legal_name' => $b->legal_name,
            'logo_url' => $b->logo_path ? Storage::disk('public')->url($b->logo_path) : null,
            'email' => $b->email,
            'phone' => $b->phone,
            'physical_address' => $b->physical_address,
            'postal_address' => $b->postal_address,
            'region' => $b->region,
            'district' => $b->district,
            'tin' => $b->tin,
            'code' => $b->code,
        ];
    }
}
