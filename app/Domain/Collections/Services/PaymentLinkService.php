<?php

namespace App\Domain\Collections\Services;

use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\PaymentLink;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Hosted checkout links: the merchant's template, and turning a submission into a
 * one-off invoice that pays through the normal invoice flow.
 */
class PaymentLinkService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly InvoiceService $invoices,
    ) {}

    /**
     * @param  array{name: string, title?: string, description?: ?string, mode: string, amount?: ?int, min_amount?: ?int, max_amount?: ?int, currency?: string, collect_name?: bool, collect_email?: bool, collect_phone?: bool, reference_label?: ?string, reference_required?: bool, success_message?: ?string, success_url?: ?string, expires_at?: ?string, max_uses?: ?int, slug?: ?string}  $data
     */
    public function create(Business $business, array $data, User $actor): PaymentLink
    {
        $data = $this->normalize($data);
        $this->validate($data);

        $link = new PaymentLink;
        $link->forceFill([
            'business_id' => $business->id,
            'slug' => $data['slug'] ?? $this->uniqueSlug(),
            'name' => $data['name'],
            'title' => ($data['title'] ?? null) ?: $data['name'],
            'description' => $data['description'] ?? null,
            'mode' => $data['mode'],
            'amount' => $data['amount'] ?? null,
            'min_amount' => $data['min_amount'] ?? null,
            'max_amount' => $data['max_amount'] ?? null,
            'currency' => $data['currency'] ?? 'TZS',
            'collect_name' => $data['collect_name'] ?? true,
            'collect_email' => $data['collect_email'] ?? false,
            'collect_phone' => $data['collect_phone'] ?? true,
            'reference_label' => $data['reference_label'] ?? null,
            'reference_required' => $data['reference_required'] ?? false,
            'success_message' => $data['success_message'] ?? null,
            'success_url' => $data['success_url'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'max_uses' => $data['max_uses'] ?? null,
            'status' => PaymentLink::STATUS_ACTIVE,
            'created_by' => $actor->id,
        ])->save();

        $this->audit->record('payment_link.created', $link, ['slug' => $link->slug, 'name' => $link->name, 'mode' => $link->mode], actor: $actor, business: $business);

        return $link;
    }

    /** @param  array<string, mixed>  $data */
    public function update(PaymentLink $link, array $data, User $actor): PaymentLink
    {
        if ($link->status === PaymentLink::STATUS_ARCHIVED) {
            throw ValidationException::withMessages(['status' => 'An archived payment link cannot be changed.']);
        }

        $data = $this->normalize($data);
        $merged = array_merge([
            'mode' => $link->mode,
            'amount' => $link->amount,
            'min_amount' => $link->min_amount,
            'max_amount' => $link->max_amount,
            'currency' => $link->currency,
        ], $data);
        $this->validate($merged);

        $fields = array_intersect_key($data, array_flip([
            'name', 'title', 'description', 'mode', 'amount', 'min_amount', 'max_amount',
            'currency', 'collect_name', 'collect_email', 'collect_phone',
            'reference_label', 'reference_required', 'success_message', 'success_url',
            'expires_at', 'max_uses',
        ]));
        if (isset($fields['title']) && $fields['title'] === '') {
            $fields['title'] = $fields['name'] ?? $link->name;
        }
        $link->forceFill($fields)->save();

        $this->audit->record('payment_link.updated', $link, ['slug' => $link->slug, 'fields' => array_keys($fields)], actor: $actor, business: $link->business);

        return $link->refresh();
    }

    public function pause(PaymentLink $link, User $actor): PaymentLink
    {
        return $this->setStatus($link, PaymentLink::STATUS_PAUSED, $actor);
    }

    public function resume(PaymentLink $link, User $actor): PaymentLink
    {
        if ($link->status !== PaymentLink::STATUS_PAUSED) {
            throw ValidationException::withMessages(['status' => 'Only a paused link can be resumed.']);
        }

        return $this->setStatus($link, PaymentLink::STATUS_ACTIVE, $actor);
    }

    public function archive(PaymentLink $link, User $actor): PaymentLink
    {
        return $this->setStatus($link, PaymentLink::STATUS_ARCHIVED, $actor);
    }

    /**
     * The payer submitted the hosted page. Build the invoice that pays this link once.
     *
     * @param  array{amount?: ?int, name?: ?string, phone?: ?string, email?: ?string, reference?: ?string}  $payer
     */
    public function redeem(PaymentLink $link, array $payer): Invoice
    {
        if (! $link->isActive()) {
            throw ValidationException::withMessages(['status' => $link->inactiveReason() ?? 'This payment link cannot be paid now.']);
        }

        $amount = $this->resolveAmount($link, $payer['amount'] ?? null);
        if ($link->collect_phone && empty($payer['phone'])) {
            throw ValidationException::withMessages(['phone' => 'A phone number is required.']);
        }
        if ($link->collect_email && empty($payer['email'])) {
            throw ValidationException::withMessages(['email' => 'An email address is required.']);
        }
        if ($link->reference_required && empty($payer['reference'])) {
            throw ValidationException::withMessages(['reference' => 'A '.($link->reference_label ?: 'reference').' is required.']);
        }

        return DB::transaction(function () use ($link, $payer, $amount) {
            $locked = PaymentLink::whereKey($link->id)->lockForUpdate()->firstOrFail();
            if (! $locked->isActive()) {
                throw ValidationException::withMessages(['status' => $locked->inactiveReason() ?? 'This payment link cannot be paid now.']);
            }

            $business = $locked->business()->firstOrFail();
            $customer = $this->findOrCreateCustomer($business, $payer);

            $description = trim(($locked->title ?: $locked->name).($payer['reference'] ?? null ? ' — '.$payer['reference'] : ''));

            $invoice = $this->invoices->create($business, [
                'customer_id' => $customer->id,
                'description' => $description,
                'allow_partial' => false,
                'lines' => [['description' => $locked->title ?: $locked->name, 'unit_amount' => $amount]],
            ]);

            $invoice->forceFill(['payment_link_id' => $locked->id])->save();
            $locked->increment('uses_count');

            $this->audit->record('payment_link.redeemed', $locked, [
                'slug' => $locked->slug,
                'invoice' => $invoice->number,
                'amount' => $amount,
            ], business: $business);

            return $invoice->refresh();
        });
    }

    /** Called when an invoice created from a link is paid (any amount of it). */
    public function recordPayment(PaymentLink $link, int $amount): void
    {
        $link->increment('paid_amount_total', $amount);
    }

    private function setStatus(PaymentLink $link, string $to, User $actor): PaymentLink
    {
        if ($link->status === $to) {
            return $link;
        }
        if ($link->status === PaymentLink::STATUS_ARCHIVED) {
            throw ValidationException::withMessages(['status' => 'This payment link is archived.']);
        }

        $from = $link->status;
        $link->forceFill(['status' => $to])->save();
        $this->audit->record("payment_link.{$to}", $link, ['slug' => $link->slug, 'from' => $from], actor: $actor, business: $link->business);

        return $link;
    }

    private function resolveAmount(PaymentLink $link, ?int $submitted): int
    {
        if ($link->mode === PaymentLink::MODE_FIXED) {
            return (int) $link->amount;
        }

        $amount = (int) ($submitted ?? 0);
        if ($amount < 1) {
            throw ValidationException::withMessages(['amount' => 'Enter the amount to pay.']);
        }
        if ($link->min_amount && $amount < $link->min_amount) {
            throw ValidationException::withMessages(['amount' => 'The least you can pay is '.number_format($link->min_amount).' '.$link->currency.'.']);
        }
        if ($link->max_amount && $amount > $link->max_amount) {
            throw ValidationException::withMessages(['amount' => 'The most you can pay is '.number_format($link->max_amount).' '.$link->currency.'.']);
        }

        return $amount;
    }

    private function findOrCreateCustomer(Business $business, array $payer): Customer
    {
        $phone = $payer['phone'] ?? null;
        $email = $payer['email'] ?? null;

        $customer = null;
        if ($phone) {
            $customer = Customer::where('business_id', $business->id)->where('phone', $phone)->first();
        }
        if (! $customer && $email) {
            $customer = Customer::where('business_id', $business->id)->where('email', $email)->first();
        }

        if (! $customer) {
            $customer = new Customer([
                'name' => $payer['name'] ?? ($phone ?: ($email ?: 'Payer')),
                'phone' => $phone,
                'email' => $email,
            ]);
            $customer->business_id = $business->id;
            $customer->save();
        }

        return $customer;
    }

    /** @param  array<string, mixed>  $data */
    private function normalize(array $data): array
    {
        if (array_key_exists('expires_at', $data) && $data['expires_at'] !== null && is_string($data['expires_at'])) {
            $data['expires_at'] = $data['expires_at'] === '' ? null : $data['expires_at'];
        }
        foreach (['amount', 'min_amount', 'max_amount', 'max_uses'] as $k) {
            if (array_key_exists($k, $data) && ($data[$k] === '' || $data[$k] === null)) {
                $data[$k] = null;
            } elseif (array_key_exists($k, $data)) {
                $data[$k] = (int) $data[$k];
            }
        }

        return $data;
    }

    private function validate(array $data): void
    {
        if (! in_array($data['mode'] ?? null, PaymentLink::MODES, true)) {
            throw ValidationException::withMessages(['mode' => 'Choose a payment-link type.']);
        }
        if ($data['mode'] === PaymentLink::MODE_FIXED) {
            if (empty($data['amount']) || $data['amount'] < 1) {
                throw ValidationException::withMessages(['amount' => 'A fixed-amount link needs an amount.']);
            }
        }
        if (! empty($data['min_amount']) && ! empty($data['max_amount']) && $data['min_amount'] > $data['max_amount']) {
            throw ValidationException::withMessages(['max_amount' => 'The maximum cannot be less than the minimum.']);
        }
        if (! empty($data['currency']) && strlen($data['currency']) !== 3) {
            throw ValidationException::withMessages(['currency' => 'Use a three-letter currency code, e.g. TZS.']);
        }
    }

    private function uniqueSlug(): string
    {
        for ($i = 0; $i < 10; $i++) {
            $slug = strtolower(Str::random(10));
            if (! PaymentLink::where('slug', $slug)->exists()) {
                return $slug;
            }
        }

        // Astronomically unlikely; still, never loop forever.
        return strtolower(Str::random(16));
    }
}
