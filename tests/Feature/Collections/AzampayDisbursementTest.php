<?php

namespace Tests\Feature\Collections;

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerEntry;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Rails\AzampayDisbursement;
use App\Domain\Payouts\Services\PayoutService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Azampay disbursements (D-033): finance sends wallet payouts; outcomes settle from the status endpoint. */
class AzampayDisbursementTest extends CollectionsTestCase
{
    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $this->privateKey);

        config([
            'nguzopay.payments.azampay.app_name' => 'nguzopay',
            'nguzopay.payments.azampay.client_id' => 'client-1',
            'nguzopay.payments.azampay.client_secret' => 'secret-1',
            'nguzopay.payments.azampay.disbursement.enabled' => true,
            'nguzopay.payments.azampay.disbursement.checksum_public_key' => openssl_pkey_get_details($key)['key'],
            'nguzopay.payments.azampay.disbursement.checksum_fields' => ['externalReferenceId', 'destination.accountNumber', 'transferDetails.amount'],
            'nguzopay.payments.azampay.disbursement.lookup_checksum_fields' => ['bankName', 'accountNumber'],
            'nguzopay.payments.azampay.disbursement.source_account' => '255620000001',
        ]);
    }

    /** A requested withdrawal of 30,000 to an Airtel wallet; signs in as NGUZO finance. */
    private function payout(string $phone = '0689000809'): Payout
    {
        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 50_000])->json('data');
        $this->simulate($intent['id'])->assertOk();
        $id = $this->postJson($this->url('payouts'), ['confirm_password' => 'password123',
            'amount' => 30_000, 'channel' => 'mobile_money', 'recipient_name' => 'Asha Mussa', 'recipient_account' => $phone,
        ])->assertCreated()->json('data.id');

        $this->signIn(User::factory()->admin()->withTwoFactor()->create());

        return Payout::findOrFail($id);
    }

    private function fake(array $routes): void
    {
        Http::fake($routes + [
            'authenticator-sandbox.azampay.co.tz/*' => Http::response(['data' => ['accessToken' => 'jwt-1', 'expire' => now()->addHour()->toIso8601String()], 'success' => true]),
        ]);
    }

    private function decryptChecksum(string $checksum): string
    {
        openssl_private_decrypt(base64_decode($checksum), $hash, $this->privateKey, OPENSSL_PKCS1_PADDING);

        return (string) $hash;
    }

    public function test_send_completes_only_after_azampay_status_confirms(): void
    {
        $payout = $this->payout();
        $this->fake([
            'api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/disburse' => Http::response(['pgReferenceId' => 'pg-1', 'message' => 'Your transaction is in process', 'success' => true, 'statusCode' => 200]),
            'api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/transactionstatus*' => Http::sequence()
                ->push(['data' => ['status' => 'pending'], 'message' => 'ok', 'success' => true])
                ->push(['data' => ['status' => 'success', 'fspReferenceId' => 'AIRTEL-77'], 'message' => 'ok', 'success' => true]),
        ]);

        $this->getJson("/api/v1/admin/payouts/{$payout->id}")->assertJsonPath('data.azampay_blocked', null);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertOk()
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.rail', 'azampay')
            ->assertJsonPath('data.rail_state', 'sent')->assertJsonPath('data.provider_reference', 'pg-1');

        Http::assertSent(function (Request $r) use ($payout) {
            if (! str_ends_with($r->url(), '/api/v1/azampay/disburse')) {
                return false;
            }

            return $r->header('Authorization')[0] === 'Bearer jwt-1'
                && $r['externalReferenceId'] === $payout->reference
                && $r['destination'] === ['countryCode' => 'TZ', 'fullName' => 'Asha Mussa', 'bankName' => 'airtel', 'accountNumber' => '255689000809', 'currency' => 'TZS']
                && $r['source']['accountNumber'] === '255620000001'
                && $r['transferDetails']['amount'] === 30000
                && abs($r['transferDetails']['dateInEpoch'] - time()) < 5
                && $this->decryptChecksum($r['checksum']) === hash('sha512', $payout->reference.'255689000809'.'30000', true);
        });

        // The unsigned callback claims success, but Azampay's status still says pending: nothing is booked.
        $callback = ['initiatorReferenceId' => $payout->reference, 'pgReferenceId' => 'pg-1', 'fspReferenceId' => 'FAKE', 'amount' => '30000', 'status' => 'success', 'message' => 'ok', 'operator' => 'Airtel'];
        $this->postJson('/api/v1/webhooks/azampay-disburse', $callback)->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('processing', $payout->refresh()->status);
        $this->assertSame(0, LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id, 'kind' => 'payout'])->count());

        // The scheduled check asks again; now Azampay confirms.
        $this->travel(3)->minutes();
        $this->artisan('nguzopay:payouts:check-azampay')->assertOk();
        $this->assertSame(['completed', 'AIRTEL-77'], [$payout->refresh()->status, $payout->external_reference]);
        $this->assertSame(1, LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id, 'kind' => 'payout'])->count());
        $this->assertLedgerBalanced();
    }

    public function test_refused_send_returns_the_payout_to_finance(): void
    {
        $payout = $this->payout();
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/*' => Http::response(['success' => false, 'message' => 'Invalid BankName.', 'status' => 400], 400)]);

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertUnprocessable()
            ->assertJsonPath('code', 'payout_refused')
            ->assertJsonPath('data.status', 'requested')->assertJsonPath('data.rail', null)
            ->assertJsonPath('data.rail_message', 'Azampay: Invalid BankName.');

        // Still payable by hand.
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/complete", ['confirm_password' => 'password123', 'external_reference' => 'BY-HAND-1'])->assertJsonPath('data.status', 'completed');
    }

    public function test_timeout_and_duplicate_keep_it_locked_and_never_resend(): void
    {
        $payout = $this->payout();
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/disburse' => fn () => throw new ConnectionException('timeout')]);

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertJsonPath('data.status', 'processing')->assertJsonPath('data.rail_state', 'ambiguous');
        // It can't be sent again while it is processing.
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertJsonValidationErrors('status');

        // The callback brings the pgReferenceId; status confirms failure → the money is withdrawable again.
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/transactionstatus*' => Http::response(['data' => ['status' => 'failure', 'message' => 'Wallet limit reached'], 'success' => true])]);
        $this->postJson('/api/v1/webhooks/azampay-disburse', ['initiatorReferenceId' => $payout->reference, 'pgReferenceId' => 'pg-9', 'status' => 'failure'])
            ->assertJsonPath('status', 'failed');
        $this->assertSame(['failed', 'Azampay: Wallet limit reached', 'pg-9'], [$payout->refresh()->status, $payout->failure_reason, $payout->provider_reference]);

        // A repeated callback is ignored.
        $this->postJson('/api/v1/webhooks/azampay-disburse', ['initiatorReferenceId' => $payout->reference, 'pgReferenceId' => 'pg-9', 'status' => 'failure'])->assertJsonPath('status', 'duplicate');
    }

    public function test_expired_request_is_rebuilt_once_and_duplicate_waits(): void
    {
        $payout = $this->payout();
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/disburse' => Http::sequence()
            ->push(['success' => true, 'message' => 'Request expired', 'status' => 400], 402)
            ->push(['success' => false, 'message' => 'Duplicate External Reference Id', 'statusCode' => 400], 403)]);

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.rail_state', 'duplicate');
        Http::assertSentCount(3); // token + two disburse calls
    }

    public function test_only_azampay_wallets_and_only_when_configured(): void
    {
        $payout = $this->payout('0754000111'); // M-Pesa
        $this->fake([]);

        $this->getJson("/api/v1/admin/payouts/{$payout->id}")->assertJsonPath('data.azampay_blocked', 'Azampay pays Airtel Money, Mixx by Yas and AzamPesa wallets only.');
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertJsonValidationErrors('payout');

        config(['nguzopay.payments.azampay.disbursement.checksum_public_key' => null]);
        $this->assertStringContainsString('checksum key', app(AzampayDisbursement::class)->cannotSend(tap($payout)->forceFill(['operator' => 'airtel'])));
        Http::assertNothingSent();
        $this->assertSame('requested', $payout->refresh()->status);
    }

    public function test_name_check_stores_the_registered_name(): void
    {
        $payout = $this->payout();
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/namelookup' => Http::response(['name' => 'ASHA MUSSA', 'fname' => 'ASHA', 'lname' => 'MUSSA', 'status' => true, 'statusCode' => 200, 'message' => 'Found'])]);

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/name-check")->assertOk()
            ->assertJsonPath('data.name_check.ok', true)->assertJsonPath('data.name_check.name', 'ASHA MUSSA');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/namelookup') && $r['bankName'] === 'airtel' && $r['accountNumber'] === '255689000809'
            && $this->decryptChecksum($r['checksum']) === hash('sha512', 'airtel255689000809', true));

        // Merchants never see the lookup or Azampay's reference.
        $this->signIn($this->owner);
        $this->getJson($this->url("payouts/{$payout->id}"))->assertJsonPath('data.name_check', null)->assertJsonPath('data.provider_reference', null);
    }

    public function test_name_check_with_no_account_is_an_error_status(): void
    {
        $payout = $this->payout();
        $this->fake(['api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/namelookup' => Http::response(['name' => '', 'status' => false, 'statusCode' => 404, 'message' => 'Account not found'], 404)]);

        $this->postJson("/api/v1/admin/payouts/{$payout->id}/name-check")->assertUnprocessable()
            ->assertJsonPath('code', 'name_check_failed')->assertJsonPath('data.name_check.ok', false);
    }

    public function test_callback_for_an_unknown_payout_is_kept_unmatched(): void
    {
        $this->postJson('/api/v1/webhooks/azampay-disburse', ['initiatorReferenceId' => 'PONOPE', 'pgReferenceId' => 'x', 'status' => 'success'])
            ->assertOk()->assertJsonPath('status', 'unmatched');
    }

    public function test_finance_can_filter_azampay_payouts_and_a_race_settles_once(): void
    {
        $payout = $this->payout();
        $this->fake([
            'api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/disburse' => Http::response(['pgReferenceId' => 'pg-1', 'success' => true]),
            'api-disbursement-sandbox.azampay.co.tz/api/v1/azampay/transactionstatus*' => Http::response(['data' => ['status' => 'success'], 'success' => true]),
        ]);
        $this->postJson("/api/v1/admin/payouts/{$payout->id}/send-azampay", ['confirm_password' => 'password123'])->assertOk();

        $this->getJson('/api/v1/admin/payouts?rail=azampay')->assertJsonCount(1, 'data')->assertJsonPath('data.0.rail', 'azampay');
        $this->getJson('/api/v1/admin/payouts?rail=manual')->assertJsonCount(0, 'data');

        // The callback and the scheduled check both confirm: booked once, no error.
        $service = app(PayoutService::class);
        $stale = Payout::findOrFail($payout->id); // loaded before either settles
        $this->assertSame('completed', $service->confirmFromRail(Payout::findOrFail($payout->id)));
        $this->assertNull($service->confirmFromRail($stale));
        $this->assertSame(1, LedgerEntry::where('kind', 'payout')->count());
        $this->assertLedgerBalanced();
    }
}
