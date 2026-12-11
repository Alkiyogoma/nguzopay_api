<?php

namespace App\Domain\Payouts\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Identity\Models\User;
use App\Domain\Payouts\Support\TanzanianBanks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A saved recipient a business pays: wallet or bank account (P3-1, D-050). */
class Beneficiary extends Model
{
    use HasUlids;

    public const CHECKS = [
        'unchecked' => 'Not checked',
        'matched' => 'Name confirmed',
        'mismatch' => 'Different name',
        'not_found' => 'Account not found',
        'unavailable' => 'Check unavailable',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'operator' => MobileOperator::class,
            'default_amount' => 'integer',
            'name_checked_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    public function scopeActive(Builder $q): void
    {
        $q->whereNull('beneficiaries.archived_at');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(BeneficiaryGroup::class, 'group_id');
    }

    public function payouts(): HasMany
    {
        return $this->hasMany(Payout::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function bankName(): ?string
    {
        return $this->bank_code ? (TanzanianBanks::ALL[$this->bank_code] ?? $this->bank_code) : null;
    }

    /** "M-Pesa" or "CRDB Bank". */
    public function via(): string
    {
        return $this->channel === 'bank' ? ($this->bankName() ?? 'Bank') : ($this->operator?->label() ?? 'Mobile money');
    }

    public function maskedAccount(): string
    {
        return str_repeat('•', 6).substr($this->account_number, -4);
    }

    /** The fields a payout needs, in the shape PayoutService::destination() reads. */
    public function payoutData(): array
    {
        return [
            'channel' => $this->channel,
            'operator' => $this->operator?->value,
            'bank_name' => $this->bankName(),
            'recipient_name' => $this->registered_name && $this->name_check === 'matched' ? $this->registered_name : $this->name,
            'recipient_account' => $this->account_number,
        ];
    }
}
