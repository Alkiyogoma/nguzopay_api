<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\ProviderRoutingRule;
use App\Domain\Collections\Services\PaymentRouter;

class ProviderRoutingTest extends CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // All three providers are "switched on for the platform"; the test
        // business keeps the default (no own-account rows), so each is usable.
        config(['nguzopay.payments.providers' => ['mock', 'snippe', 'azampay'], 'nguzopay.payments.default_provider' => 'snippe']);
    }

    public function test_router_falls_back_to_business_default_when_no_rules_match(): void
    {
        $picked = app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Airtel, 1_000);
        $this->assertSame('snippe', $picked);
    }

    public function test_vodacom_rule_routes_mpesa_to_azampay(): void
    {
        ProviderRoutingRule::create([
            'business_id' => null, 'channel' => null, 'operator' => 'mpesa',
            'min_amount' => null, 'max_amount' => null,
            'provider' => 'azampay', 'priority' => 100, 'enabled' => true,
        ]);

        $this->assertSame('azampay', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Mpesa, 1_000));
        $this->assertSame('snippe', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Airtel, 1_000));
    }

    public function test_amount_band_rule_wins_over_operator_rule_at_higher_priority(): void
    {
        ProviderRoutingRule::create([
            'business_id' => null, 'operator' => 'mpesa',
            'provider' => 'snippe', 'priority' => 50, 'enabled' => true,
        ]);
        ProviderRoutingRule::create([
            'business_id' => null, 'min_amount' => 100_000,
            'provider' => 'azampay', 'priority' => 500, 'enabled' => true,
        ]);

        $this->assertSame('azampay', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Mpesa, 100_000));
        $this->assertSame('snippe', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Mpesa, 50_000));
    }

    public function test_business_scoped_rule_overrides_platform_rule(): void
    {
        ProviderRoutingRule::create([
            'business_id' => null, 'operator' => 'airtel',
            'provider' => 'snippe', 'priority' => 100, 'enabled' => true,
        ]);
        ProviderRoutingRule::create([
            'business_id' => $this->business->id, 'operator' => 'airtel',
            // Lower priority than the platform rule, but business-scope sorts first.
            'provider' => 'azampay', 'priority' => 10, 'enabled' => true,
        ]);

        $this->assertSame('azampay', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Airtel, 1_000));
    }

    public function test_disabled_rule_is_ignored(): void
    {
        ProviderRoutingRule::create([
            'business_id' => null, 'operator' => 'mpesa',
            'provider' => 'azampay', 'priority' => 100, 'enabled' => false,
        ]);
        $this->assertSame('snippe', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Mpesa, 1_000));
    }

    public function test_rule_pointing_at_provider_not_switched_on_is_skipped(): void
    {
        config(['nguzopay.payments.providers' => ['snippe']]);
        ProviderRoutingRule::create([
            'business_id' => null, 'operator' => 'mpesa',
            'provider' => 'azampay', 'priority' => 500, 'enabled' => true,
        ]);
        // Azampay isn't enabled on the platform, so the router falls back to the default.
        $this->assertSame('snippe', app(PaymentRouter::class)->pick($this->business, 'mobile_money', MobileOperator::Mpesa, 1_000));
    }
}
