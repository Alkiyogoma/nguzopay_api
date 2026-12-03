<?php

namespace App\Domain\Collections\Services;

use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Models\Business;

/**
 * Fees on a collection. The merchant absorbs both (D-015): the payer pays the
 * invoice amount, and the merchant receives amount − provider fee − NguzoPay fee.
 *
 * NguzoPay's fee comes from the most specific rate card (D-041):
 *   1. a card for this business (provider beats channel beats "any")
 *   2. the business's flat override (fee_bps / fee_fixed, set before rate cards)
 *   3. a platform card (provider beats channel beats "any")
 *   4. NGUZOPAY_FEE_BPS / NGUZOPAY_FEE_FIXED
 */
class FeeCalculator
{
    public function platformFee(Business $business, int $amount, ?string $provider = null, ?string $channel = null): int
    {
        return $this->quote($business, $amount, $provider, $channel)['fee'];
    }

    /**
     * @return array{fee: int, source: string, card: ?RateCard}
     */
    public function quote(?Business $business, int $amount, ?string $provider = null, ?string $channel = null): array
    {
        $cards = RateCard::query()
            ->where(fn ($q) => $q->whereNull('business_id')->when($business, fn ($w) => $w->orWhere('business_id', $business->id)))
            ->where(fn ($q) => $q->whereNull('channel')->when($channel, fn ($w) => $w->orWhere('channel', $channel)))
            ->where(fn ($q) => $q->whereNull('provider')->when($provider, fn ($w) => $w->orWhere('provider', $provider)))
            ->get()
            ->sortByDesc(fn (RateCard $c) => $c->specificity());

        $own = $cards->first(fn (RateCard $c) => $c->business_id !== null);
        if ($own) {
            return ['fee' => min($amount, $own->fee($amount)), 'source' => 'business_card', 'card' => $own];
        }

        if ($business && ($business->fee_bps !== null || $business->fee_fixed !== null)) {
            $bps = $business->fee_bps ?? (int) config('nguzopay.pricing.fee_bps');
            $fixed = $business->fee_fixed ?? (int) config('nguzopay.pricing.fee_fixed');

            return ['fee' => min($amount, (int) round($amount * $bps / 10_000) + (int) $fixed), 'source' => 'business_override', 'card' => null];
        }

        $platform = $cards->first();
        if ($platform) {
            return ['fee' => min($amount, $platform->fee($amount)), 'source' => 'platform_card', 'card' => $platform];
        }

        $fee = (int) round($amount * (int) config('nguzopay.pricing.fee_bps') / 10_000) + (int) config('nguzopay.pricing.fee_fixed');

        return ['fee' => min($amount, $fee), 'source' => 'default', 'card' => null];
    }

    /** Provider fee when the provider does not report it. */
    public function estimatedProviderFee(string $provider, int $amount): int
    {
        $bps = (int) config("nguzopay.payments.{$provider}.fee_bps", 0);

        return (int) round($amount * $bps / 10_000);
    }

    /**
     * @return array{provider_fee: int, platform_fee: int, net: int}
     */
    public function split(Business $business, int $amount, int $providerFee, ?string $provider = null, ?string $channel = null): array
    {
        $providerFee = min($providerFee, $amount);
        $platformFee = min($this->platformFee($business, $amount, $provider, $channel), $amount - $providerFee);

        return [
            'provider_fee' => $providerFee,
            'platform_fee' => $platformFee,
            'net' => $amount - $providerFee - $platformFee,
        ];
    }
}
