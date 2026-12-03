<?php

namespace App\Domain\Billing\Models;

use App\Domain\Business\Models\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A month of NguzoPay fees on a business's own provider accounts (D-043). */
class FeeStatement extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_start' => 'date',
            'period_end' => 'date',
            'due_date' => 'date',
            'sent_at' => 'datetime',
            'reminded_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class)->withTrashed();
    }

    /** The bill as an invoice from NGUZO's own business, payable online (D-045). */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function toPortal(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'period' => $this->period_start->format('F Y'),
            'period_start' => $this->period_start->toDateString(),
            'payments_count' => $this->payments_count,
            'payments_amount' => $this->payments_amount,
            'payment_fees' => $this->payment_fees,
            'payouts_count' => $this->payouts_count,
            'payout_fees' => $this->payout_fees,
            'total' => $this->total,
            'status' => $this->status,
            'due_date' => $this->due_date?->toDateString(),
            // Open and past the due date.
            'overdue' => $this->status === 'open' && $this->due_date && $this->due_date->lt(now(config('nguzopay.settlement.timezone'))->startOfDay()),
            'sent_at' => $this->sent_at?->toIso8601String(),
            // Pay online: the bill's invoice page (mobile money, control number).
            'pay_url' => $this->status === 'open' && $this->invoice_id ? $this->invoice?->publicUrl() : null,
            'reference' => $this->reference,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'business' => $this->relationLoaded('business') && $this->business ? ['id' => $this->business->id, 'name' => $this->business->displayName(), 'code' => $this->business->code] : null,
        ];
    }
}
