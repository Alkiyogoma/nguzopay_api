<?php

namespace App\Domain\Billing\Pricing;

use App\Domain\Business\Models\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * NguzoPay's fee for a channel and/or provider (D-041). A card with no business is the
 * platform price; a card with a business overrides it for that business only.
 */
class RateCard extends Model
{
    public const PLATFORM = 'platform';

    /** Payments to the business's own provider account (D-043). */
    public const OWN = 'own';

    public const ACCOUNTS = [self::PLATFORM => "NguzoPay's account", self::OWN => 'Own account'];

    use HasUlids;

    public const CHANNELS = ['mobile_money' => 'Mobile money', 'bank' => 'Bank'];

    public const PROVIDERS = [
        'snippe' => 'Snippe', 'azampay' => 'Azampay', 'selcom' => 'Selcom', 'azampay_billpay' => 'Azampay Bill Pay',
        'crdb' => 'CRDB control number', 'nmb' => 'NMB control number', 'mock' => 'Test (mock)',
    ];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fee_bps' => 'integer', 'fee_fixed' => 'integer', 'min_fee' => 'integer', 'max_fee' => 'integer'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function fee(int $amount): int
    {
        $fee = (int) round($amount * $this->fee_bps / 10_000) + $this->fee_fixed;
        if ($this->min_fee !== null) {
            $fee = max($fee, $this->min_fee);
        }
        if ($this->max_fee !== null) {
            $fee = min($fee, $this->max_fee);
        }

        return max(0, $fee);
    }

    /** Higher is more specific: business beats platform, provider beats channel. */
    public function specificity(): int
    {
        return ($this->business_id ? 4 : 0) + ($this->provider ? 2 : 0) + ($this->channel ? 1 : 0);
    }
}
