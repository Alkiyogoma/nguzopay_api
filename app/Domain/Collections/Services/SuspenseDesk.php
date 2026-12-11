<?php

namespace App\Domain\Collections\Services;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\SuspenseItem;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Models\LedgerAccount;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The suspense queue and exception desk (P2-1, D-049).
 *
 * Money that reached NguzoPay's provider account with no request behind it is booked to the
 * `suspense` liability (debit provider clearing, credit suspense) and stays there until NGUZO:
 *  - assigns it to a business (and invoice): suspense released, then a normal payment is recorded;
 *  - refunds it to the payer: approved, sent by finance, then booked out when sent;
 *  - writes it off as unclaimed: suspense → `suspense_income`.
 * Each of these is proposed by one admin and approved by another (maker-checker).
 * Items that hold no NguzoPay money (reversals, wrong currency, unmatched payout callbacks,
 * money on a business's own account) can also be dismissed with a note by one admin.
 */
class SuspenseDesk
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly PaymentRecorder $recorder,
        private readonly AuditLogger $audit,
    ) {}

    public function suspenseAccount(): LedgerAccount
    {
        return $this->ledger->account('suspense', AccountType::Liability);
    }

    public function incomeAccount(): LedgerAccount
    {
        return $this->ledger->account('suspense_income', AccountType::Revenue);
    }

    /**
     * Put an item in the queue. One item per provider event and kind, so a replayed event
     * never books the money twice.
     *
     * @param  array{amount?: ?int, currency?: ?string, provider_reference?: ?string, payer_phone?: ?string, payer_name?: ?string, business_id?: ?string, payment_id?: ?string, received_at?: mixed}  $data
     */
    public function capture(string $kind, string $provider, string $summary, array $data = [], ?InboundEvent $event = null, ?User $actor = null): SuspenseItem
    {
        if ($event && ($existing = SuspenseItem::where('inbound_event_id', $event->id)->where('kind', $kind)->first())) {
            return $existing;
        }

        $connection = $event?->provider_connection_id ? ProviderConnection::find($event->provider_connection_id) : null;
        $amount = isset($data['amount']) && $data['amount'] > 0 ? (int) $data['amount'] : null;
        $currency = strtoupper((string) ($data['currency'] ?? 'TZS')) ?: 'TZS';
        // Only money on NguzoPay's own provider account, in shillings, is NguzoPay's to hold.
        $holds = $kind === 'unmatched_payment' && $amount !== null && ! $connection && $currency === 'TZS';

        try {
            return DB::transaction(function () use ($kind, $provider, $summary, $data, $event, $actor, $connection, $amount, $currency, $holds) {
                $item = SuspenseItem::create([
                    'reference' => $this->reference(),
                    'kind' => $kind,
                    'provider' => $provider,
                    'inbound_event_id' => $event?->id,
                    'provider_connection_id' => $connection?->id,
                    'own_account' => (bool) $connection,
                    'business_id' => $data['business_id'] ?? $connection?->business_id,
                    'payment_id' => $data['payment_id'] ?? null,
                    'amount' => $amount,
                    'currency' => mb_substr($currency, 0, 3),
                    'holds_money' => $holds,
                    'provider_reference' => isset($data['provider_reference']) ? mb_substr((string) $data['provider_reference'], 0, 120) : null,
                    'payer_phone' => isset($data['payer_phone']) ? mb_substr((string) $data['payer_phone'], 0, 20) : null,
                    'payer_name' => isset($data['payer_name']) ? mb_substr((string) $data['payer_name'], 0, 120) : null,
                    'summary' => mb_substr($summary, 0, 255),
                    'received_at' => $data['received_at'] ?? $event?->created_at ?? now(),
                ]);

                if ($holds) {
                    $this->ledger->post('suspense.received', $item, [
                        [$this->ledger->providerClearing($provider), $amount, 0],
                        [$this->suspenseAccount(), 0, $amount],
                    ], "Suspense {$item->reference}");
                }

                $this->audit->record('suspense.created', $item, array_filter([
                    'reference' => $item->reference, 'kind' => $kind, 'provider' => $provider, 'amount' => $amount, 'event' => $event?->id,
                ]), actor: $actor, business: $item->business_id ? Business::withTrashed()->find($item->business_id) : null);

                return $item;
            });
        } catch (UniqueConstraintViolationException) {
            // The same event was captured at the same moment by another worker.
            return SuspenseItem::where('inbound_event_id', $event?->id)->where('kind', $kind)->firstOrFail();
        }
    }

    /**
     * Maker: propose assigning, refunding or writing off. Nothing moves until another admin approves.
     *
     * @param  array{business_id?: ?string, invoice_id?: ?string, refund_phone?: ?string, note: string}  $data
     */
    public function propose(SuspenseItem $item, string $action, array $data, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $action, $data, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['open']);

            $proposal = ['action' => $action, 'note' => mb_substr(trim($data['note']), 0, 255)];

            if ($action === 'assign') {
                if (! $item->amount) {
                    throw ValidationException::withMessages(['action' => 'This item has no amount to assign.']);
                }
                $business = Business::find($data['business_id'] ?? null) ?? throw ValidationException::withMessages(['business_id' => 'Choose the business.']);
                if ($item->own_account && $business->id !== $item->business_id) {
                    throw ValidationException::withMessages(['business_id' => 'This money is on the business\'s own provider account; it can only be assigned to that business.']);
                }
                if (! $item->own_account && ! $item->holds_money) {
                    throw ValidationException::withMessages(['action' => 'NguzoPay does not hold this money, so it cannot be assigned.']);
                }
                $this->ensureReferenceFree($item);
                $proposal['business_id'] = $business->id;

                if (! empty($data['invoice_id'])) {
                    $invoice = Invoice::where('business_id', $business->id)->find($data['invoice_id'])
                        ?? throw ValidationException::withMessages(['invoice_id' => 'That invoice is not this business\'s.']);
                    if (! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid], true)) {
                        throw ValidationException::withMessages(['invoice_id' => 'That invoice is not open.']);
                    }
                    $proposal['invoice_id'] = $invoice->id;
                    $proposal['invoice_number'] = $invoice->number;
                }
            } elseif (! $item->holds_money) {
                throw ValidationException::withMessages(['action' => 'NguzoPay does not hold this money. Dismiss it with a note instead.']);
            } elseif ($action === 'refund') {
                $phone = preg_replace('/\D/', '', (string) ($data['refund_phone'] ?? $item->payer_phone));
                if (strlen($phone) < 9) {
                    throw ValidationException::withMessages(['refund_phone' => 'Enter the number to refund.']);
                }
                $proposal['refund_phone'] = $phone;
            }

            $item->forceFill(['status' => 'pending_approval', 'proposal' => $proposal, 'proposed_by' => $admin->id, 'proposed_at' => now(), 'approved_by' => null, 'approved_at' => null])->save();
            $this->audit->record('suspense.proposed', $item, $proposal + ['reference' => $item->reference], actor: $admin);

            return $item;
        });
    }

    /** The maker takes the proposal back. */
    public function withdraw(SuspenseItem $item, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['pending_approval']);
            if ($item->proposed_by !== $admin->id) {
                throw ValidationException::withMessages(['item' => 'Only the admin who proposed it can withdraw it.']);
            }
            $this->reopen($item);
            $this->audit->record('suspense.withdrawn', $item, ['reference' => $item->reference], actor: $admin);

            return $item;
        });
    }

    /** Checker: send it back with a reason. */
    public function reject(SuspenseItem $item, string $note, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $note, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['pending_approval']);
            $this->checker($item, $admin);
            $proposal = $item->proposal;
            $this->reopen($item);
            $this->audit->record('suspense.rejected', $item, ['reference' => $item->reference, 'action' => $proposal['action'] ?? null, 'note' => mb_substr(trim($note), 0, 255)], actor: $admin);

            return $item;
        });
    }

    /** Checker: approve and carry out the proposal. */
    public function approve(SuspenseItem $item, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['pending_approval']);
            $this->checker($item, $admin);
            $p = $item->proposal;
            $item->forceFill(['approved_by' => $admin->id, 'approved_at' => now()]);

            match ($p['action']) {
                'assign' => $this->assign($item, $p, $admin),
                'refund' => $this->approveRefund($item, $admin),
                'write_off' => $this->writeOff($item, $p, $admin),
            };

            return $item->fresh();
        });
    }

    /** Finance sent the approved refund. Only now does the money leave the books. */
    public function markRefunded(SuspenseItem $item, string $reference, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $reference, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['refund_approved']);

            $this->ledger->post('suspense.refunded', $item, [
                [$this->suspenseAccount(), (int) $item->amount, 0],
                [$this->ledger->providerClearing($item->provider), 0, (int) $item->amount],
            ], "Refund of suspense {$item->reference}");

            $this->resolve($item, 'refunded', $item->proposal['note'] ?? null, $admin, mb_substr(trim($reference), 0, 120));
            $this->audit->record('suspense.refunded', $item, ['reference' => $item->reference, 'amount' => $item->amount, 'to' => $item->proposal['refund_phone'] ?? null, 'transfer' => $item->resolution_reference], actor: $admin);

            return $item;
        });
    }

    /** No NguzoPay money involved: close it with a note. */
    public function dismiss(SuspenseItem $item, string $note, User $admin): SuspenseItem
    {
        return DB::transaction(function () use ($item, $note, $admin) {
            $item = $this->lock($item);
            $this->expect($item, ['open']);
            if ($item->holds_money) {
                throw ValidationException::withMessages(['item' => 'NguzoPay holds this money: assign, refund or write it off.']);
            }
            $this->resolve($item, 'dismissed', mb_substr(trim($note), 0, 255), $admin);
            $this->audit->record('suspense.dismissed', $item, ['reference' => $item->reference, 'note' => $item->resolution_note], actor: $admin);

            return $item;
        });
    }

    public function note(SuspenseItem $item, string $note, User $admin): void
    {
        $this->audit->record('suspense.noted', $item, ['reference' => $item->reference, 'note' => mb_substr(trim($note), 0, 500)], actor: $admin);
    }

    private function assign(SuspenseItem $item, array $p, User $admin): void
    {
        $this->ensureReferenceFree($item);
        $business = Business::findOrFail($p['business_id']);
        $invoice = ! empty($p['invoice_id']) ? Invoice::with('customer')->find($p['invoice_id']) : null;
        if ($invoice && ! in_array($invoice->status, [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid], true)) {
            $invoice = null; // paid meanwhile: the money becomes an unallocated payment / credit instead
        }

        if ($item->holds_money) {
            // Out of suspense; the payment below books it to the business like any other payment.
            $this->ledger->post('suspense.released', $item, [
                [$this->suspenseAccount(), (int) $item->amount, 0],
                [$this->ledger->providerClearing($item->provider), 0, (int) $item->amount],
            ], "Suspense {$item->reference} assigned to {$business->code}");
        }

        $payment = $this->recorder->record($business, $invoice?->customer, [
            'provider' => $item->provider,
            'own_account' => $item->own_account,
            'provider_reference' => $item->provider_reference ?? $item->reference,
            'channel' => 'mobile_money',
            'payer_phone' => $item->payer_phone,
            'payer_name' => $item->payer_name,
            'amount' => (int) $item->amount,
            'paid_at' => $item->received_at,
            'details' => ['via' => 'Suspense '.$item->reference],
        ], null, $invoice);

        $item->forceFill(['payment_id' => $payment->id, 'business_id' => $business->id]);
        $this->resolve($item, 'assigned', $p['note'] ?? null, $admin);
        $this->audit->record('suspense.assigned', $item, array_filter(['reference' => $item->reference, 'amount' => $item->amount, 'receipt' => $payment->receipt_number, 'invoice' => $invoice?->number]), actor: $admin, business: $business);
    }

    /** A payment can't be recorded twice under one provider reference. */
    private function ensureReferenceFree(SuspenseItem $item): void
    {
        $existing = $item->provider_reference
            ? Payment::where('provider', $item->provider)->where('provider_reference', $item->provider_reference)->value('receipt_number')
            : null;
        if ($existing) {
            throw ValidationException::withMessages(['action' => "A payment with this provider reference is already recorded (receipt {$existing}). Check with the provider before assigning."]);
        }
    }

    private function approveRefund(SuspenseItem $item, User $admin): void
    {
        $item->forceFill(['status' => 'refund_approved'])->save();
        $this->audit->record('suspense.refund_approved', $item, ['reference' => $item->reference, 'amount' => $item->amount, 'to' => $item->proposal['refund_phone'] ?? null], actor: $admin);
    }

    private function writeOff(SuspenseItem $item, array $p, User $admin): void
    {
        $this->ledger->post('suspense.written_off', $item, [
            [$this->suspenseAccount(), (int) $item->amount, 0],
            [$this->incomeAccount(), 0, (int) $item->amount],
        ], "Suspense {$item->reference} written off");

        $this->resolve($item, 'written_off', $p['note'] ?? null, $admin);
        $this->audit->record('suspense.written_off', $item, ['reference' => $item->reference, 'amount' => $item->amount], actor: $admin);
    }

    private function resolve(SuspenseItem $item, string $resolution, ?string $note, User $admin, ?string $reference = null): void
    {
        $item->forceFill([
            'status' => 'resolved', 'resolution' => $resolution, 'resolution_note' => $note,
            'resolution_reference' => $reference, 'resolved_by' => $admin->id, 'resolved_at' => now(),
        ])->save();
    }

    private function reopen(SuspenseItem $item): void
    {
        $item->forceFill(['status' => 'open', 'proposal' => null, 'proposed_by' => null, 'proposed_at' => null])->save();
    }

    private function checker(SuspenseItem $item, User $admin): void
    {
        if ($item->proposed_by === $admin->id) {
            throw ValidationException::withMessages(['item' => 'A different admin must approve or reject what you proposed.']);
        }
    }

    private function lock(SuspenseItem $item): SuspenseItem
    {
        return SuspenseItem::whereKey($item->id)->lockForUpdate()->firstOrFail();
    }

    private function expect(SuspenseItem $item, array $states): void
    {
        if (! in_array($item->status, $states, true)) {
            throw ValidationException::withMessages(['item' => 'This item has changed. Refresh and try again.']);
        }
    }

    private function reference(): string
    {
        do {
            $ref = 'SUS-'.now(config('nguzopay.settlement.timezone'))->format('ymd').'-'.Str::upper(Str::random(4));
        } while (SuspenseItem::where('reference', $ref)->exists());

        return $ref;
    }
}
