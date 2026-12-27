<?php

namespace Tests\Feature\Collections;

use App\Domain\Business\Enums\StaffRole;
use App\Domain\Collections\Models\Settlement;
use App\Domain\Identity\Models\User;
use App\Domain\Payouts\Models\Payout;
use Illuminate\Support\Carbon;

/** P1-2: a settlement opened, for the merchant and for NGUZO. */
class SettlementDetailTest extends CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config(['nguzopay.settlement.cutoff' => '15:00', 'nguzopay.pricing.fee_bps' => 100]);
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00', 'Africa/Dar_es_Salaam'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Two payments, a settlement account, the 15:00 sweep and NGUZO paying the payout. */
    private function settled(): Settlement
    {
        $customer = $this->customer();
        foreach ([40_000, 60_000] as $amount) {
            $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => $amount])->json('data');
            $this->simulate($intent['id'])->assertOk();
        }
        $this->putJson($this->url('payouts/settlement-account'), ['confirm_password' => 'password123',
            'channel' => 'bank', 'bank_name' => 'CRDB Bank', 'recipient_name' => 'Nguzo Academy Ltd', 'recipient_account' => '0150123456789',
        ])->assertOk();

        $this->artisan('nguzopay:settlements:close', ['--date' => '2026-12-01'])->assertSuccessful();

        return Settlement::sole();
    }

    public function test_the_merchant_sees_totals_breakdown_payout_and_history(): void
    {
        $settlement = $this->settled();

        $admin = User::factory()->admin()->withTwoFactor()->create(['name' => 'Finance Person']);
        $this->signIn($admin);
        $payout = Payout::where('settlement_id', $settlement->id)->sole();
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/complete", ['confirm_password' => 'password123', 'external_reference' => 'CRDB-EFT-77'])->assertOk();

        $this->signIn($this->owner);
        $res = $this->getJson($this->url("settlements/{$settlement->id}"))->assertOk();

        $res->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.net_amount', 99_000)
            ->assertJsonPath('data.payout_reference', 'CRDB-EFT-77')
            ->assertJsonPath('payout.status', 'completed')
            ->assertJsonPath('payout.recipient_account', '••••••6789')
            ->assertJsonPath('breakdown.0.provider', 'mock')
            ->assertJsonPath('breakdown.0.payments', 2)
            ->assertJsonPath('breakdown.0.gross', 100_000)
            ->assertJsonPath('breakdown.0.net', 99_000);
        $this->assertNotNull($res->json('window.first_paid_at'));

        $actions = collect($res->json('timeline'))->pluck('action')->all();
        $this->assertSame('settlement.created', $actions[0]);
        $this->assertContains('payout.completed', $actions);
        // NGUZO staff are shown as "NguzoPay" to merchants.
        $this->assertSame('NguzoPay', collect($res->json('timeline'))->firstWhere('action', 'payout.completed')['by']);
    }

    public function test_the_settlement_payments_list_filters_and_exports(): void
    {
        $settlement = $this->settled();

        // A later payment is not part of the settlement.
        Carbon::setTestNow(Carbon::parse('2026-12-01 16:00', 'Africa/Dar_es_Salaam'));
        $intent = $this->requestPayment(['customer_id' => $this->customer()['id'], 'amount' => 10_000])->json('data');
        $this->simulate($intent['id'])->assertOk();

        $list = $this->getJson($this->url("payments?settlement_id={$settlement->id}"))->assertOk();
        $this->assertSame(2, $list->json('meta.total'));
        $this->assertSame(100_000, collect($list->json('summary'))->firstWhere('key', 'received')['value']);

        $print = $this->getJson($this->url("reports/payments/export?settlement_id={$settlement->id}&format=json"))->assertOk();
        $this->assertCount(2, $print->json('data.rows'));
        $this->assertContains('Settlement of 1 Dec 2026', $print->json('data.filters'));
    }

    public function test_other_businesses_cannot_open_it(): void
    {
        $settlement = $this->settled();

        $stranger = User::factory()->create();
        $other = $this->businessWith($stranger, StaffRole::Owner, ['status' => 'active']);
        $this->signIn($stranger);

        $this->getJson("/api/v1/businesses/{$other->id}/settlements/{$settlement->id}")->assertNotFound();
        $this->getJson("/api/v1/businesses/{$this->business->id}/settlements/{$settlement->id}")->assertForbidden();
    }

    public function test_nguzo_sees_the_full_account_and_staff_names(): void
    {
        $settlement = $this->settled();
        $admin = User::factory()->admin()->withTwoFactor()->create(['name' => 'Finance Person']);
        $this->signIn($admin);
        $payout = Payout::where('settlement_id', $settlement->id)->sole();
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/fail", ['confirm_password' => 'password123', 'reason' => 'Account closed'])->assertOk();

        $res = $this->getJson("/api/v1/admin/settlements/{$settlement->id}")->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.business.code', $this->business->code)
            ->assertJsonPath('payout.recipient_account', '0150123456789')
            ->assertJsonPath('payout.failure_reason', 'Account closed');
        $this->assertSame('Finance Person', collect($res->json('timeline'))->firstWhere('action', 'payout.failed')['by']);

        $this->signIn($this->owner);
        $this->getJson("/api/v1/admin/settlements/{$settlement->id}")->assertForbidden();
    }
}
