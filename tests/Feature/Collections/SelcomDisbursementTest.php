<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerEntry;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Rails\SelcomDisbursement;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Selcom payouts (P3): finance sends; the outcome settles from Selcom's status endpoint. */
class SelcomDisbursementTest extends CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config([
            'nguzopay.payments.providers' => ['mock', 'snippe', 'azampay', 'selcom'],
            'nguzopay.payments.default_provider' => 'mock',
            'nguzopay.payments.selcom.base_url' => 'https://apigw.selcommobile.test',
            'nguzopay.payments.selcom.vendor' => 'TILL6TEST',
            'nguzopay.payments.selcom.api_key' => 'selcom-key',
            'nguzopay.payments.selcom.api_secret' => 'selcom-secret',
            'nguzopay.payments.selcom.timeout' => 5,
            'nguzopay.payments.selcom.disbursement.enabled' => true,
            'nguzopay.payments.selcom.disbursement.payout_min' => 1000,
            'nguzopay.payments.webhook_base_url' => 'https://api.nguzo.test',
        ]);
    }

    /** A requested withdrawal of 30,000; signs in as NGUZO finance to drive admin endpoints. */
    private function payout(array $destination = ['channel' => 'mobile_money', 'recipient_account' => '0689000809']): Payout
    {
        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 50_000])->json('data');
        $this->simulate($intent['id'])->assertOk();
        $id = $this->postJson($this->url('payouts'), $destination + ['confirm_password' => 'password123', 'amount' => 30_000, 'recipient_name' => 'Asha Mussa'])
            ->assertCreated()->json('data.id');

        $this->signIn(User::factory()->admin()->withTwoFactor()->create());

        return Payout::findOrFail($id);
    }

    private function send(Payout $payout)
    {
        return $this->postJson("/api/v1/admin/payouts/{$payout->id}/send/selcom", ['confirm_password' => 'password123']);
    }

    private function selcomOk(string $transid, string $state, int $amount = 30_000, string $reference = 'sel-po-1', ?int $fee = null): array
    {
        return [
            'resultcode' => '000',
            'message' => 'Success',
            'data' => [[
                'transid' => $transid,
                'reference' => $reference,
                'payment_status' => $state,
                'amount' => $amount,
                'fee' => $fee,
            ]],
        ];
    }

    private function postCallback(array $body, ?string $ip = null)
    {
        return $this->call('POST', '/api/v1/webhooks/selcom-payouts', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $ip ?? '127.0.0.1',
        ], json_encode($body));
    }

    public function test_wallet_payout_completes_from_status_and_books_fee(): void
    {
        $payout = $this->payout();
        Http::fake([
            'apigw.selcommobile.test/v1/utilitypayment/process' => Http::response([
                'resultcode' => '000',
                'message' => 'Accepted',
                'data' => [['transid' => $payout->reference, 'reference' => 'sel-po-1', 'payment_status' => 'PENDING']],
            ]),
            'apigw.selcommobile.test/v1/utilitypayment/query*' => Http::sequence()
                ->push($this->selcomOk($payout->reference, 'PENDING'))
                ->push($this->selcomOk($payout->reference, 'COMPLETED', fee: 1500)),
        ]);

        $rails = collect($this->getJson("/api/v1/admin/payouts/{$payout->id}")->json('data.rails'))->keyBy('code');
        $this->assertNull($rails['selcom']['blocked']);

        $this->send($payout)->assertOk()
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.rail', 'selcom')
            ->assertJsonPath('data.rail_state', 'sent')->assertJsonPath('data.provider_reference', 'sel-po-1');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/utilitypayment/process')
            && $r->header('Authorization')[0] === 'SELCOM '.base64_encode('selcom-key')
            && $r->header('Digest-Method')[0] === 'HS256'
            && $r['vendor'] === 'TILL6TEST'
            && $r['transid'] === $payout->reference
            && $r['amount'] === 30_000
            && $r['utilitycode'] === 'AIRTEL'
            && $r['utilityref'] === '255689000809'
            && $r['msisdn'] === '255689000809'
            && $r['webhook'] === base64_encode('https://api.nguzo.test/api/v1/webhooks/selcom-payouts'));

        // The callback arrives before Selcom's status endpoint says completed: nothing is booked.
        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'COMPLETED'])
            ->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('processing', $payout->refresh()->status);

        // The reconciler polls again and finds it completed; the Selcom fee is recorded.
        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'COMPLETED'])
            ->assertOk()->assertJsonPath('status', 'completed');
        $payout->refresh();
        $this->assertSame(['completed', 1500], [$payout->status, $payout->rail_fee]);

        $entry = LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id, 'kind' => 'payout'])->sole();
        $lines = $entry->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->key => [$l->debit, $l->credit]]);
        $this->assertSame([1500, 0], $lines['payout_costs']);
        $this->assertSame([0, 31_500], $lines['provider_clearing:selcom']);
        $this->assertLedgerBalanced();
    }

    public function test_bank_payout_uses_bank_code_and_unknown_banks_are_refused(): void
    {
        $this->postJson($this->url('payouts'), ['confirm_password' => 'password123', 'amount' => 10_000, 'channel' => 'bank', 'bank_name' => 'Bank of Nowhere', 'recipient_name' => 'Shule Ltd', 'recipient_account' => '0150123456'])
            ->assertUnprocessable()->assertJsonValidationErrors('bank_name');

        $payout = $this->payout(['channel' => 'bank', 'bank_name' => 'crdb bank plc', 'recipient_account' => '0150 1234 5678']);
        $this->assertSame('CRDB Bank', $payout->bank_name);

        Http::fake(['apigw.selcommobile.test/*' => Http::response([
            'resultcode' => '000', 'message' => 'ok',
            'data' => [['transid' => $payout->reference, 'reference' => 'sel-po-2', 'payment_status' => 'PENDING']],
        ])]);
        $this->send($payout)->assertOk()->assertJsonPath('data.rail_state', 'sent');

        Http::assertSent(fn (Request $r) => $r['utilitycode'] === 'BANK'
            && $r['utilityref'] === 'CRDB'
            && $r['account_number'] === '015012345678'
            && ! isset($r['msisdn']));
    }

    public function test_minimum_and_switch_are_enforced(): void
    {
        $payout = $this->payout();

        config(['nguzopay.payments.selcom.disbursement.payout_min' => 50_000]);
        $this->assertStringContainsString('50,000 or more', app(SelcomDisbursement::class)->cannotSend($payout));

        config(['nguzopay.payments.selcom.disbursement.payout_min' => 1000, 'nguzopay.payments.selcom.disbursement.enabled' => false]);
        $this->assertStringContainsString('switched off', app(SelcomDisbursement::class)->cannotSend($payout));

        $this->send($payout)->assertUnprocessable()->assertJsonValidationErrors('payout');
        Http::assertNothingSent();
    }

    public function test_unclear_send_learns_the_reference_from_the_status_endpoint(): void
    {
        $payout = $this->payout();
        Http::fake(function (Request $r) use ($payout) {
            if (str_ends_with($r->url(), '/v1/utilitypayment/process')) {
                throw new ConnectionException('timed out');
            }

            return Http::response($this->selcomOk($payout->reference, 'COMPLETED'));
        });

        $this->send($payout)->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.rail_state', 'ambiguous')
            ->assertJsonPath('data.provider_reference', null);

        // The next callback (or the reconciler) asks Selcom's status endpoint, which
        // confirms the payout went through and reports the provider reference.
        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'COMPLETED'])
            ->assertOk()->assertJsonPath('status', 'completed');

        $payout->refresh();
        $this->assertSame(['completed', 'sel-po-1'], [$payout->status, $payout->provider_reference]);
    }

    public function test_failed_payout_frees_the_balance(): void
    {
        $payout = $this->payout();
        Http::fake([
            'apigw.selcommobile.test/v1/utilitypayment/process' => Http::response([
                'resultcode' => '000', 'data' => [['transid' => $payout->reference, 'reference' => 'sel-po-1', 'payment_status' => 'PENDING']],
            ]),
            'apigw.selcommobile.test/v1/utilitypayment/query*' => Http::response(
                $this->selcomOk($payout->reference, 'FAILED') + ['message' => 'Recipient wallet is blocked']
            ),
        ]);
        $this->send($payout)->assertOk();

        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'FAILED'])
            ->assertOk()->assertJsonPath('status', 'failed');
        $payout->refresh();
        $this->assertSame('failed', $payout->status);
        $this->assertSame(0, LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id])->count());
    }

    public function test_callback_without_a_matching_payout_opens_a_suspense_item(): void
    {
        $this->postCallback(['transid' => 'POSTRAY123', 'payment_status' => 'COMPLETED'])
            ->assertOk()->assertJsonPath('status', 'unmatched');

        $this->assertSame('unmatched', InboundEvent::where('provider', 'selcom_payout')->sole()->status);
    }

    public function test_callback_ip_allowlist_is_enforced(): void
    {
        $payout = $this->payout();
        Http::fake(['apigw.selcommobile.test/v1/utilitypayment/process' => Http::response([
            'resultcode' => '000', 'data' => [['transid' => $payout->reference, 'reference' => 'sel-po-1', 'payment_status' => 'PENDING']],
        ])]);
        $this->send($payout)->assertOk();

        config(['nguzopay.payments.selcom.disbursement.callback_ips' => ['102.22.99.1']]);

        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'COMPLETED'], ip: '203.0.113.10')
            ->assertForbidden();
        $this->assertSame(0, InboundEvent::where('provider', 'selcom_payout')->count());

        Http::fake(['apigw.selcommobile.test/v1/utilitypayment/query*' => Http::response($this->selcomOk($payout->reference, 'COMPLETED'))]);
        $this->postCallback(['transid' => $payout->reference, 'payment_status' => 'COMPLETED'], ip: '102.22.99.1')
            ->assertOk()->assertJsonPath('status', 'completed');
    }
}
