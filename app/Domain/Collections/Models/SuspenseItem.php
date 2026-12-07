<?php

namespace App\Domain\Collections\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money or a money event NguzoPay could not match (P2-1, D-049). */
class SuspenseItem extends Model
{
    use HasUlids;

    public const KINDS = [
        'unmatched_payment' => 'Payment with no request',
        'reversal' => 'Provider reversed a payment',
        'currency' => 'Unexpected currency',
        'payout_unmatched' => 'Payout callback with no payout',
        'manual' => 'Added by NguzoPay',
    ];

    /** Resolutions that move money need a second admin's approval. */
    public const MONEY_ACTIONS = ['assign', 'refund', 'write_off'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'own_account' => 'boolean',
            'holds_money' => 'boolean',
            'proposal' => 'array',
            'received_at' => 'datetime',
            'proposed_at' => 'datetime',
            'approved_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class)->withTrashed();
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(InboundEvent::class, 'inbound_event_id');
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function isOpen(): bool
    {
        return $this->status !== 'resolved';
    }

    /** Whole days since the money (or event) arrived. */
    public function ageDays(): int
    {
        return (int) $this->received_at->diffInDays(now());
    }

    public function toAdmin(): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name ?? $u->email] : null;
        $proposal = $this->proposal;
        if ($proposal && ! empty($proposal['business_id'])) {
            $b = Business::withTrashed()->find($proposal['business_id']);
            $proposal['business'] = $b ? ['id' => $b->id, 'name' => $b->displayName(), 'code' => $b->code] : null;
        }

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'kind' => $this->kind,
            'kind_label' => self::KINDS[$this->kind] ?? $this->kind,
            'provider' => $this->provider,
            'own_account' => $this->own_account,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'holds_money' => $this->holds_money,
            'provider_reference' => $this->provider_reference,
            'payer_phone' => $this->payer_phone,
            'payer_name' => $this->payer_name,
            'summary' => $this->summary,
            'received_at' => $this->received_at->toIso8601String(),
            'age_days' => $this->ageDays(),
            'status' => $this->status,
            'business' => $this->business ? ['id' => $this->business->id, 'name' => $this->business->displayName(), 'code' => $this->business->code] : null,
            'payment' => $this->payment ? ['id' => $this->payment->id, 'receipt_number' => $this->payment->receipt_number, 'amount' => $this->payment->amount, 'business_id' => $this->payment->business_id] : null,
            'inbound_event_id' => $this->inbound_event_id,
            'proposal' => $proposal,
            'proposed_by' => $person($this->proposer),
            'proposed_at' => $this->proposed_at?->toIso8601String(),
            'approved_by' => $person($this->approver),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'resolution' => $this->resolution,
            'resolution_note' => $this->resolution_note,
            'resolution_reference' => $this->resolution_reference,
            'resolved_by' => $person($this->resolver),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
        ];
    }
}
