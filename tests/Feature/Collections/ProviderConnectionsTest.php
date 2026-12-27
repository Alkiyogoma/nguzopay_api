<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Enums\StaffRole;
use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\Payment;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerAccount;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Payouts\Models\Payout;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Per-business providers and own accounts (D-043). */
class ProviderConnectionsTest extends CollectionsTestCase
{
    private const OWN_KEY = 'snp_own_key';

    private const OWN_SECRET = 'whsec_own';

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config([
            'nguzopay.payments.snippe.api_key' => 'snp_platform_key',
            'nguzopay.payments.snippe.webhook_secret' => 'whsec_platform',
            'nguzopay.payments.webhook_base_url' => 'https://api.nguzo.test',
        ]);
    }

    private int $balanceStatus = 200;

    private function useOwnSnippe(array $extra = []): ProviderConnection
    {
        Http::fake(['api.snippe.sh/v1/payments/balance' => fn () => Http::response($this->balanceStatus === 200 ? ['data' => ['available' => ['value' => 0, 'currency' => 'TZS']]] : ['message' => 'invalid'], $this->balanceStatus)]);
        $this->putJson($this->url('providers/snippe'), $extra + [
            'mode' => 'own',
            'confirm_password' => 'password123',
            'credentials' => ['api_key' => self::OWN_KEY, 'webhook_secret' => self::OWN_SECRET],
        ])->assertOk()->assertJsonPath('test.ok', true)->assertJsonPath('data.mode', 'own')->assertJsonPath('data.active', true);

        return ProviderConnection::where('business_id', $this->business->id)->where('provider', 'snippe')->sole();
    }

    private function snippeWebhook(string $url, array $data, string $secret)
    {
        $raw = json_encode(['id' => 'evt_'.uniqid(), 'type' => 'payment.completed', 'data' => $data]);
        $ts = (string) time();

        return $this->call('POST', $url, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', "{$ts}.{$raw}", $secret),
        ], $raw);
    }

    public function test_without_a_choice_the_business_uses_nguzopay_accounts_and_can_switch_one_off(): void
    {
        $rows = collect($this->getJson($this->url('providers'))->assertOk()->json('data'))->keyBy('code');
        $this->assertSame(['platform', 'platform', 'platform'], [$rows['snippe']['mode'], $rows['azampay']['mode'], $rows['mock']['mode']]);
        $this->assertSame('off', $rows['selcom']['mode']); // NguzoPay hasn't switched Selcom on
        $this->assertTrue($rows['selcom']['own_available']);

        $this->putJson($this->url('providers/snippe'), ['mode' => 'off'])->assertOk()->assertJsonPath('data.mode', 'off');
        $customer = $this->customer();
        $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000, 'provider' => 'snippe'])
            ->assertUnprocessable()->assertJsonValidationErrors('provider');
        $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000])->assertCreated(); // falls back to another provider

        // Selcom through NguzoPay is not offered, so it can't be chosen that way.
        $this->putJson($this->url('providers/selcom'), ['mode' => 'platform'])->assertUnprocessable()->assertJsonValidationErrors('mode');
    }

    public function test_the_provider_list_shows_what_a_payment_request_can_use(): void
    {
        $this->getJson($this->url('providers'))->assertOk()
            ->assertJsonPath('mobile_money', ['snippe', 'azampay', 'mock'])
            ->assertJsonPath('default_mobile_money', config('nguzopay.payments.default_provider'));

        $this->putJson($this->url('providers/azampay'), ['mode' => 'off'])->assertOk();
        $this->getJson($this->url('providers'))->assertJsonPath('mobile_money', ['snippe', 'mock']);

        // A provider the business switched off can't be chosen for a payment request, nor for a retry.
        $customer = $this->customer();
        $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000, 'provider' => 'azampay'])
            ->assertUnprocessable()->assertJsonValidationErrors(['provider' => 'not switched on for this business']);
    }

    public function test_own_keys_need_the_password_are_tested_and_never_shown_back(): void
    {
        $this->putJson($this->url('providers/snippe'), ['mode' => 'own', 'credentials' => ['api_key' => self::OWN_KEY, 'webhook_secret' => self::OWN_SECRET]])
            ->assertStatus(422);

        $connection = $this->useOwnSnippe();
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payments/balance') && $r->header('Authorization')[0] === 'Bearer '.self::OWN_KEY);

        $row = collect($this->getJson($this->url('providers'))->json('data'))->firstWhere('code', 'snippe');
        $this->assertStringNotContainsString(self::OWN_KEY, json_encode($row));
        $this->assertSame([true, true], array_column($row['fields'], 'filled'));
        $this->assertSame("https://api.nguzo.test/api/v1/webhooks/snippe/{$connection->webhook_token}", $row['webhook_url']);
        $this->assertNotSame(self::OWN_KEY, $connection->getRawOriginal('credentials'));

        // A blank secret keeps the saved one; a refused key fails the test and stops new payments.
        $this->balanceStatus = 401;
        $this->putJson($this->url('providers/snippe'), ['mode' => 'own', 'confirm_password' => 'password123', 'credentials' => ['api_key' => '', 'webhook_secret' => '']])
            ->assertUnprocessable()->assertJsonPath('code', 'provider_keys_rejected')
            ->assertJsonPath('data.test.ok', false)->assertJsonPath('data.test.message', 'Snippe refused this API key.')->assertJsonPath('data.data.active', false);
        $this->assertSame(self::OWN_KEY, $connection->refresh()->credentials['api_key']);

        $customer = $this->customer();
        $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000, 'provider' => 'snippe'])->assertUnprocessable();
    }

    public function test_own_account_payment_goes_to_the_business_and_only_the_fee_is_owed(): void
    {
        RateCard::create(['account' => 'own', 'fee_bps' => 100, 'fee_fixed' => 0]);           // 1% on own accounts
        RateCard::create(['account' => 'platform', 'fee_bps' => 300, 'fee_fixed' => 0]);      // 3% through NguzoPay
        $connection = $this->useOwnSnippe();

        Http::fake(['api.snippe.sh/v1/payments' => Http::response(['data' => ['reference' => 'own-ref-1', 'status' => 'pending']], 201)]);
        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 50_000, 'provider' => 'snippe'])->assertCreated()->json('data');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payments')
            && $r->header('Authorization')[0] === 'Bearer '.self::OWN_KEY
            && $r['webhook_url'] === "https://api.nguzo.test/api/v1/webhooks/snippe/{$connection->webhook_token}");

        $data = ['reference' => 'own-ref-1', 'status' => 'completed', 'amount' => ['value' => 50_000, 'currency' => 'TZS'], 'settlement' => ['fees' => ['value' => 1000, 'currency' => 'TZS']]];

        // Signed with NguzoPay's secret on the business's URL: refused.
        $this->snippeWebhook("/api/v1/webhooks/snippe/{$connection->webhook_token}", $data, 'whsec_platform')->assertUnauthorized();
        // The business's secret on NguzoPay's URL: refused too.
        $this->snippeWebhook('/api/v1/webhooks/snippe', $data, self::OWN_SECRET)->assertUnauthorized();

        $this->snippeWebhook("/api/v1/webhooks/snippe/{$connection->webhook_token}", $data, self::OWN_SECRET)->assertOk();
        $payment = Payment::where('payment_intent_id', $intent['id'])->sole();
        $this->assertTrue($payment->own_account);
        $this->assertSame([500, 1000, 49_000], [$payment->platform_fee, $payment->provider_fee, $payment->net_amount]);

        // NguzoPay owes the business nothing; the business owes NguzoPay TZS 500.
        $ledger = app(Ledger::class);
        $this->assertSame(0, $ledger->balance($ledger->merchantPayable($this->business)));
        $this->assertSame(500, $ledger->balance(LedgerAccount::where('key', "fee_receivable:{$this->business->id}")->sole()));
        $this->assertSame(0, Payment::settleable()->count());
        $this->getJson($this->url('payouts/balance'))->assertJsonPath('data.available', 0);
        $this->assertLedgerBalanced();

        // Month end: one statement; finance records the transfer.
        $this->travel(1)->months();
        $this->artisan('nguzopay:fees:statements')->assertOk();
        $statement = FeeStatement::sole();
        $this->assertSame([1, 50_000, 500, 'open'], [$statement->payments_count, $statement->payments_amount, $statement->total, $statement->status]);
        $this->getJson($this->url('fee-statements'))->assertJsonPath('data.0.total', 500);

        $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $this->postJson("/api/v1/admin/fee-statements/{$statement->id}/settle", ['action' => 'paid', 'note' => 'NMB TRF 8812', 'confirm_password' => 'password123'])
            ->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertSame(0, $ledger->balance(LedgerAccount::where('key', "fee_receivable:{$this->business->id}")->sole()));
        $this->artisan('nguzopay:fees:statements')->assertOk();
        $this->assertSame(1, FeeStatement::count()); // never billed twice
        $this->assertLedgerBalanced();
    }

    public function test_events_from_one_account_never_confirm_another_accounts_payment(): void
    {
        // A NguzoPay-account payment with reference "shared-ref".
        Http::fake(['api.snippe.sh/v1/payments' => Http::response(['data' => ['reference' => 'shared-ref', 'status' => 'pending']], 201)]);
        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000, 'provider' => 'snippe'])->assertCreated()->json('data');

        // Another business's own account claims that reference with its own (valid) secret.
        $other = $this->businessWith(User::factory()->create(), StaffRole::Owner, ['status' => 'active']);
        $foreign = new ProviderConnection(['business_id' => $other->id, 'provider' => 'snippe', 'mode' => 'own', 'enabled' => true, 'status' => 'active', 'webhook_token' => str_repeat('a', 40)]);
        $foreign->id = $foreign->newUniqueId();
        $foreign->credentials = ['api_key' => 'x', 'webhook_secret' => 'whsec_foreign'];
        $foreign->save();

        $this->snippeWebhook('/api/v1/webhooks/snippe/'.str_repeat('a', 40), ['reference' => 'shared-ref', 'status' => 'completed', 'amount' => ['value' => 5_000, 'currency' => 'TZS']], 'whsec_foreign')->assertOk();
        $this->assertSame(0, Payment::count());
        $this->assertSame('unmatched', InboundEvent::latest('id')->value('status'));
        $this->assertNotSame('succeeded', $this->getJson($this->url("payment-intents/{$intent['id']}"))->json('data.status'));
    }

    public function test_payout_from_the_business_own_balance(): void
    {
        config(['nguzopay.payouts.own_fee_fixed' => 300]);
        $connection = $this->useOwnSnippe(['payouts_enabled' => true]);
        $this->assertTrue($connection->payouts_enabled);

        Http::fake([
            'api.snippe.sh/v1/payouts/send' => Http::response(['data' => ['reference' => 'own-po-1', 'status' => 'pending']], 201),
            'api.snippe.sh/v1/payouts/own-po-1' => Http::response(['data' => ['reference' => 'own-po-1', 'status' => 'completed', 'external_reference' => 'AIR-1', 'amount' => ['value' => 20_000, 'currency' => 'TZS']]]),
        ]);

        $id = $this->postJson($this->url('payouts/direct'), [
            'confirm_password' => 'password123', 'provider' => 'snippe', 'amount' => 20_000,
            'channel' => 'mobile_money', 'recipient_name' => 'Juma Ali', 'recipient_account' => '0689000809',
        ])->assertCreated()->assertJsonPath('data.status', 'processing')->assertJsonPath('data.own_account', true)->json('data.id');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payouts/send')
            && $r->header('Authorization')[0] === 'Bearer '.self::OWN_KEY
            && $r['webhook_url'] === "https://api.nguzo.test/api/v1/webhooks/snippe-payouts/{$connection->webhook_token}");

        $this->travel(3)->minutes();
        $this->artisan('nguzopay:payouts:check-rails')->assertOk();
        $payout = Payout::findOrFail($id);
        $this->assertSame(['completed', 'direct', 300], [$payout->status, $payout->kind, $payout->fee]);

        // Not NguzoPay's money: only the TZS 300 fee is owed.
        $this->assertSame(300, app(Ledger::class)->balance(LedgerAccount::where('key', "fee_receivable:{$this->business->id}")->sole()));
        $this->assertFalse(LedgerAccount::where('key', 'payout_float')->exists());
        $this->assertLedgerBalanced();

        // Without payouts switched on it is refused.
        $connection->forceFill(['payouts_enabled' => false])->save();
        $this->postJson($this->url('payouts/direct'), ['confirm_password' => 'password123', 'provider' => 'snippe', 'amount' => 20_000, 'channel' => 'mobile_money', 'recipient_name' => 'Juma Ali', 'recipient_account' => '0689000809'])
            ->assertUnprocessable()->assertJsonValidationErrors('provider');
    }

    public function test_nguzo_can_switch_a_business_provider_off(): void
    {
        $this->signIn(User::factory()->admin()->withTwoFactor()->create());
        $this->postJson("/api/v1/admin/businesses/{$this->business->id}/providers/snippe/block", ['reason' => 'Chargeback review', 'confirm_password' => 'password123'])->assertOk();

        $this->signIn($this->owner);
        $row = collect($this->getJson($this->url('providers'))->json('data'))->firstWhere('code', 'snippe');
        $this->assertSame([false, true], [$row['active'], $row['blocked']]);
        $this->putJson($this->url('providers/snippe'), ['mode' => 'platform'])->assertUnprocessable();
    }
}
