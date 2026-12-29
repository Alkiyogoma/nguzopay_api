<?php

namespace App\Domain\Collections\Models;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hosted checkout link a merchant shares (QR, Instagram bio, invoice email).
 * On submission a one-off Invoice is created; the invoice's public page then
 * drives the usual payment flow.
 */
class PaymentLink extends Model
{
    use HasUlids;

    public const MODE_FIXED = 'fixed';
    public const MODE_OPEN = 'open';
    public const MODE_DONATION = 'donation';

    public const MODES = [self::MODE_FIXED, self::MODE_OPEN, self::MODE_DONATION];

    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_ARCHIVED = 'archived';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'min_amount' => 'integer',
            'max_amount' => 'integer',
            'collect_name' => 'boolean',
            'collect_email' => 'boolean',
            'collect_phone' => 'boolean',
            'reference_required' => 'boolean',
            'expires_at' => 'datetime',
            'max_uses' => 'integer',
            'uses_count' => 'integer',
            'paid_amount_total' => 'integer',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'payment_link_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE
            && ! $this->isExpired()
            && ! $this->reachedMaxUses();
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function reachedMaxUses(): bool
    {
        return $this->max_uses !== null && $this->uses_count >= $this->max_uses;
    }

    /** The reason a link cannot be paid now (expired, paused, archived, maxed). */
    public function inactiveReason(): ?string
    {
        if ($this->status === self::STATUS_ARCHIVED) {
            return 'This payment link is no longer available.';
        }
        if ($this->status === self::STATUS_PAUSED) {
            return 'This payment link is paused.';
        }
        if ($this->isExpired()) {
            return 'This payment link has expired.';
        }
        if ($this->reachedMaxUses()) {
            return 'This payment link is closed.';
        }

        return null;
    }

    public function publicUrl(): string
    {
        return rtrim((string) config('nguzopay.frontend_url'), '/').'/l/'.$this->slug;
    }

    public function toPortal(): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'url' => $this->publicUrl(),
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description,
            'mode' => $this->mode,
            'amount' => $this->amount,
            'min_amount' => $this->min_amount,
            'max_amount' => $this->max_amount,
            'currency' => $this->currency,
            'collect_name' => $this->collect_name,
            'collect_email' => $this->collect_email,
            'collect_phone' => $this->collect_phone,
            'reference_label' => $this->reference_label,
            'reference_required' => $this->reference_required,
            'success_message' => $this->success_message,
            'success_url' => $this->success_url,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'max_uses' => $this->max_uses,
            'uses_count' => $this->uses_count,
            'paid_amount_total' => $this->paid_amount_total,
            'status' => $this->status,
            'active' => $this->isActive(),
            'inactive_reason' => $this->inactiveReason(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
