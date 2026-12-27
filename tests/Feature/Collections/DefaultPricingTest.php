<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Collections\Services\FeeCalculator;
use App\Domain\Payouts\Services\PayoutService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Default prices on NguzoPay's provider accounts (D-044). */
class DefaultPricingTest extends CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Put back what the parent test case clears: the seeded cards and the configured payout fees.
        (require database_path('migrations/2026_12_04_000200_seed_default_rate_cards.php'))->up();
        DB::table('rate_cards')->insert(['id' => strtolower((string) Str::ulid()), 'account' => 'own', 'fee_bps' => 50, 'fee_fixed' => 0, 'note' => 'own default', 'created_at' => now(), 'updated_at' => now()]);
        config(['nguzopay.payouts.provider_fees' => (require config_path('nguzopay.php'))['payouts']['provider_fees']]);
        config(['nguzopay.payments.providers' => ['snippe', 'azampay', 'selcom']]);
    }

    public function test_payment_fees_per_provider(): void
    {
        $fees = app(FeeCalculator::class);
        $quote = fn (string $provider, string $channel) => $fees->quote($this->business, 100_000, $provider, $channel)['fee'];

        $this->assertSame(3000, $quote('snippe', 'mobile_money'));   // 3%
        $this->assertSame(3000, $quote('selcom', 'mobile_money'));   // 3%
        $this->assertSame(1500, $quote('azampay', 'mobile_money'));  // 1.5%
        $this->assertSame(1500, $quote('azampay', 'bank'));          // Azampay bank checkout too
        $this->assertSame(3000, $quote('crdb', 'bank'));             // TZS 3,000 per payment
        $this->assertSame(3000, $fees->quote($this->business, 1_000_000, 'crdb', 'bank')['fee']);

        // Own accounts: 0.5% on every provider (D-045), and TZS 500 per payout.
        $this->assertSame(500, $fees->quote($this->business, 100_000, 'snippe', 'mobile_money', RateCard::OWN)['fee']);
        $this->assertSame(500, $fees->quote($this->business, 100_000, 'azampay', 'mobile_money', RateCard::OWN)['fee']);
        $this->assertSame(500, (require config_path('nguzopay.php'))['payouts']['own_fee_fixed']);
        $this->assertSame(50, (require config_path('nguzopay.php'))['pricing']['own_fee_bps']);
        $this->assertSame(4, RateCard::where('account', 'platform')->whereNull('business_id')->count());
    }

    public function test_payout_fee_is_the_cheapest_provider_that_can_pay(): void
    {
        $payouts = app(PayoutService::class);
        $to = fn (string $channel, ?string $operator = null) => ['channel' => $channel, 'operator' => $operator];

        // Uses Snippe, Selcom and Azampay through NguzoPay.
        $this->assertSame(500, $payouts->feeFor($this->business, $to('mobile_money', 'airtel')));  // Azampay pays it
        $this->assertSame(2000, $payouts->feeFor($this->business, $to('mobile_money', 'halopesa'))); // Snippe/Selcom
        $this->assertSame(2000, $payouts->feeFor($this->business, $to('bank')));
        $this->assertSame(500, $payouts->balance($this->business)['fee']);                          // "from"

        // Snippe only.
        $this->putJson($this->url('providers/azampay'), ['mode' => 'off'])->assertOk();
        $this->putJson($this->url('providers/selcom'), ['mode' => 'off'])->assertOk();
        $this->assertSame(2000, $payouts->feeFor($this->business, $to('mobile_money', 'airtel')));

        // None of them: the general withdrawal fee.
        $this->putJson($this->url('providers/snippe'), ['mode' => 'off'])->assertOk();
        $this->assertSame((int) config('nguzopay.payouts.fee_fixed'), $payouts->feeFor($this->business, $to('bank')));
    }

    public function test_a_withdrawal_is_charged_the_fee(): void
    {
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config(['nguzopay.payments.providers' => ['mock', 'snippe', 'azampay', 'selcom']]);
        RateCard::where('provider', 'mock')->delete();

        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 50_000, 'provider' => 'mock'])->json('data');
        $this->simulate($intent['id'])->assertOk();

        $this->postJson($this->url('payouts'), ['confirm_password' => 'password123', 'amount' => 10_000, 'channel' => 'bank', 'bank_name' => 'CRDB Bank', 'recipient_name' => 'Shule Ltd', 'recipient_account' => '0150123456'])
            ->assertCreated()->assertJsonPath('data.fee', 2000);
    }
}
