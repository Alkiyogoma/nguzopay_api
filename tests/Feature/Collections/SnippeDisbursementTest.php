<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerAccount;
use App\Domain\Ledger\Models\LedgerEntry;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Rails\SnippeDisbursement;
use App\Domain\Payouts\Support\TanzanianBanks;
use App\Domain\Platform\Models\AuditLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Snippe payouts (D-042): finance sends; the outcome settles from Snippe's status endpoint. */
class SnippeDisbursementTest extends CollectionsTestCase
{
    private const SECRET = 'whsec_test';

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
        config([
            'nguzopay.payments.snippe.api_key' => 'snp_test_key',
            'nguzopay.payments.snippe.webhook_secret' => self::SECRET,
            'nguzopay.payments.snippe.payouts_enabled' => true,
            'nguzopay.payments.webhook_base_url' => 'https://api.nguzo.test',
        ]);
    }

    /** A requested withdrawal of 30,000; signs in as NGUZO finance. */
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
        return $this->postJson("/api/v1/admin/payouts/{$payout->id}/send/snippe", ['confirm_password' => 'password123']);
    }

    private function snippePayout(string $status, int $amount = 30_000, array $extra = []): array
    {
        return ['status' => 'success', 'code' => 200, 'data' => $extra + [
            'reference' => 'snp-po-1', 'status' => $status, 'external_reference' => 'AIRTEL-77',
            'amount' => ['currency' => 'TZS', 'value' => $amount], 'fees' => ['currency' => 'TZS', 'value' => 1500],
        ]];
    }

    private function webhook(string $type, string $path = 'snippe-payouts', ?string $secret = null)
    {
        $raw = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['reference' => 'snp-po-1', 'status' => explode('.', $type)[1], 'amount' => ['value' => 30_000, 'currency' => 'TZS']]]);
        $ts = (string) time();

        return $this->call('POST', "/api/v1/webhooks/{$path}", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', "{$ts}.{$raw}", $secret ?? self::SECRET),
        ], $raw);
    }

    public function test_wallet_payout_completes_from_status_and_books_snippe_fee(): void
    {
        $payout = $this->payout();
        Http::fake([
            'api.snippe.sh/v1/payouts/send' => Http::response(['status' => 'success', 'code' => 201, 'data' => ['reference' => 'snp-po-1', 'status' => 'pending', 'fees' => ['currency' => 'TZS', 'value' => 1500]]], 201),
            'api.snippe.sh/v1/payouts/snp-po-1' => Http::sequence()->push($this->snippePayout('pending'))->push($this->snippePayout('completed')),
        ]);

        $rails = collect($this->getJson("/api/v1/admin/payouts/{$payout->id}")->json('data.rails'))->keyBy('code');
        $this->assertNull($rails['snippe']['blocked']);

        $this->send($payout)->assertOk()
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.rail', 'snippe')
            ->assertJsonPath('data.rail_state', 'sent')->assertJsonPath('data.provider_reference', 'snp-po-1')
            ->assertJsonPath('data.rail_message', 'Accepted by Snippe (Snippe fee TZS 1,500).');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payouts/send')
            && $r->header('Authorization')[0] === 'Bearer snp_test_key'
            && $r->header('Idempotency-Key')[0] === $payout->reference
            && $r['amount'] === 30_000 && $r['channel'] === 'mobile'
            && $r['recipient_phone'] === '255689000809' && $r['recipient_name'] === 'Asha Mussa'
            && $r['webhook_url'] === 'https://api.nguzo.test/api/v1/webhooks/snippe-payouts'
            && $r['metadata']['payout_reference'] === $payout->reference);

        // A signed event arrives while Snippe's status still says pending: nothing is booked.
        $this->webhook('payout.completed')->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('processing', $payout->refresh()->status);

        // The second event finds the status completed.
        $this->webhook('payout.completed')->assertOk()->assertJsonPath('status', 'completed');
        $payout->refresh();
        $this->assertSame(['completed', 'AIRTEL-77', 1500], [$payout->status, $payout->external_reference, $payout->rail_fee]);

        // Paid from the Snippe balance: merchant payable −30,000; Snippe clearing −31,500; payout cost +1,500.
        $entry = LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id, 'kind' => 'payout'])->sole();
        $lines = $entry->lines()->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->key => [$l->debit, $l->credit]]);
        $this->assertSame([1500, 0], $lines['payout_costs']);
        $this->assertSame([0, 31_500], $lines['provider_clearing:snippe']);
        $this->assertFalse(LedgerAccount::where('key', 'payout_float')->exists());
        $this->assertLedgerBalanced();
    }

    public function test_bank_payout_uses_snippe_bank_code_and_unknown_banks_are_refused(): void
    {
        $this->assertSame('CRDB', TanzanianBanks::codeFor('CRDB Bank PLC'));
        $this->assertSame('NMB', TanzanianBanks::codeFor('National Microfinance Bank'));
        $this->assertNull(TanzanianBanks::codeFor('Bank of Nowhere'));

        $this->postJson($this->url('payouts'), ['confirm_password' => 'password123', 'amount' => 10_000, 'channel' => 'bank', 'bank_name' => 'Bank of Nowhere', 'recipient_name' => 'Shule Ltd', 'recipient_account' => '0150123456'])
            ->assertUnprocessable()->assertJsonValidationErrors('bank_name');

        $payout = $this->payout(['channel' => 'bank', 'bank_name' => 'crdb bank plc', 'recipient_account' => '0150 1234 5678']);
        $this->assertSame('CRDB Bank', $payout->bank_name);

        Http::fake(['api.snippe.sh/v1/payouts/send' => Http::response(['status' => 'success', 'code' => 201, 'data' => ['reference' => 'snp-po-1', 'status' => 'pending']], 201)]);
        $this->send($payout)->assertOk()->assertJsonPath('data.rail_state', 'sent');

        Http::assertSent(fn (Request $r) => $r['channel'] === 'bank' && $r['recipient_bank'] === 'CRDB'
            && $r['recipient_account'] === '015012345678' && ! isset($r['recipient_phone']));
    }

    public function test_networks_minimum_and_switch_are_enforced(): void
    {
        $mpesa = $this->payout(['channel' => 'mobile_money', 'recipient_account' => '0754000809']);
        $rails = collect($this->getJson("/api/v1/admin/payouts/{$mpesa->id}")->json('data.rails'))->keyBy('code');
        $this->assertStringContainsString('not M-Pesa', $rails['snippe']['blocked']);
        $this->send($mpesa)->assertUnprocessable()->assertJsonValidationErrors('payout');

        config(['nguzopay.payments.snippe.payout_min' => 50_000]);
        $airtel = $mpesa->replicate()->fill(['reference' => 'POMINTEST001', 'operator' => 'airtel']);
        $this->assertStringContainsString('50,000 or more', app(SnippeDisbursement::class)->cannotSend($airtel));

        config(['nguzopay.payments.snippe.payouts_enabled' => false, 'nguzopay.payments.snippe.payout_min' => 5000]);
        $this->assertStringContainsString('switched off', app(SnippeDisbursement::class)->cannotSend($airtel));
        Http::assertNothingSent();
    }

    public function test_insufficient_balance_returns_the_payout_to_finance(): void
    {
        $payout = $this->payout();
        Http::fake(['api.snippe.sh/*' => Http::response(['status' => 'error', 'code' => 500, 'error_code' => 'payment_failed', 'message' => 'insufficient balance: available 5000, required 31500'], 500)]);

        $this->send($payout)->assertUnprocessable()->assertJsonPath('code', 'payout_refused')
            ->assertJsonPath('data.status', 'requested')->assertJsonPath('data.rail', null)
            ->assertJsonPath('data.rail_message', 'Snippe: insufficient balance: available 5000, required 31500. Top up the Snippe balance, then send again.');
    }

    public function test_unclear_send_is_repeated_with_the_same_key_and_body(): void
    {
        $payout = $this->payout();
        $sends = [];
        Http::fake(function (Request $r) use (&$sends) {
            if (str_ends_with($r->url(), '/v1/payouts/send')) {
                $sends[] = [$r->header('Idempotency-Key')[0], $r->body()];
                if (count($sends) === 1) {
                    throw new ConnectionException('timed out');
                }

                return Http::response(['status' => 'success', 'code' => 201, 'data' => ['reference' => 'snp-po-1', 'status' => 'pending']], 201);
            }

            return Http::response($this->snippePayout('completed'));
        });

        $this->send($payout)->assertOk()->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.rail_state', 'ambiguous')->assertJsonPath('data.provider_reference', null);

        $this->travel(3)->minutes();
        $this->artisan('nguzopay:payouts:check-rails')->assertOk();

        $this->assertSame(['completed', 'snp-po-1'], [$payout->refresh()->status, $payout->provider_reference]);
        $this->assertCount(2, $sends);
        $this->assertSame($sends[0], $sends[1]); // same Idempotency-Key, same body
        $this->assertSame($payout->reference, $sends[0][0]);
    }

    public function test_failed_payout_frees_the_balance(): void
    {
        $payout = $this->payout();
        Http::fake([
            'api.snippe.sh/v1/payouts/send' => Http::response(['data' => ['reference' => 'snp-po-1', 'status' => 'pending']], 201),
            'api.snippe.sh/v1/payouts/snp-po-1' => Http::response($this->snippePayout('failed', extra: ['failure_reason' => 'Recipient wallet is blocked'])),
        ]);
        $this->send($payout)->assertOk();

        $this->webhook('payout.failed')->assertOk()->assertJsonPath('status', 'failed');
        $this->assertSame(['failed', 'Snippe: Recipient wallet is blocked'], [$payout->refresh()->status, $payout->failure_reason]);
        $this->assertSame(0, LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id])->count());
    }

    public function test_events_must_be_signed_and_match_a_payout(): void
    {
        $payout = $this->payout();
        Http::fake(['api.snippe.sh/v1/payouts/send' => Http::response(['data' => ['reference' => 'snp-po-1', 'status' => 'pending']], 201)]);
        $this->send($payout)->assertOk();

        $this->webhook('payout.completed', secret: 'wrong')->assertUnauthorized();
        $this->assertSame('rejected', InboundEvent::where('provider', 'snippe_payout')->latest('id')->value('status'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/v1/payouts/snp-po-1'));

        Payout::whereKey($payout->id)->update(['provider_reference' => 'snp-po-other']);
        $this->webhook('payout.completed')->assertOk()->assertJsonPath('status', 'unmatched');
        $this->assertSame('processing', $payout->refresh()->status);
    }

    public function test_payout_events_on_the_collections_url_and_reversals(): void
    {
        $payout = $this->payout();
        Http::fake([
            'api.snippe.sh/v1/payouts/send' => Http::response(['data' => ['reference' => 'snp-po-1', 'status' => 'pending']], 201),
            'api.snippe.sh/v1/payouts/snp-po-1' => Http::sequence()->push($this->snippePayout('completed'))->push($this->snippePayout('reversed')),
        ]);
        $this->send($payout)->assertOk();

        // Snippe's account-level webhook points at /webhooks/snippe: payout events are handed over.
        $this->webhook('payout.completed', 'snippe')->assertOk()->assertJsonPath('status', 'completed');

        // Reversed after completing: flagged for finance, nothing booked automatically.
        $this->webhook('payout.reversed', 'snippe')->assertOk();
        $payout->refresh();
        $this->assertSame(['completed', 'reversed'], [$payout->status, $payout->rail_state]);
        $this->assertTrue(AuditLog::where('action', 'payout.reversed_by_rail')->exists());
        $this->assertSame(1, LedgerEntry::where(['source_type' => 'Payout', 'source_id' => $payout->id])->count());
    }
}
