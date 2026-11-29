<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Billers\AzampayBillPayAuth;
use App\Domain\Collections\Models\BillerCall;
use App\Domain\Collections\Models\Payment;
use Illuminate\Testing\TestResponse;

class AzampayBillPayTest extends CollectionsTestCase
{
    private const SECRET = 'billpay-test-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nguzopay.payments.azampay_billpay.secret' => self::SECRET,
            'nguzopay.payments.azampay_billpay.user_id' => 'azampay',
            'nguzopay.payments.azampay_billpay.min_amount' => 1000,
            'nguzopay.payments.azampay_billpay.fee_bps' => 100,
        ]);
    }

    private function jwt(array $claims = [], string $secret = self::SECRET): string
    {
        $head = AzampayBillPayAuth::base64UrlEncode(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = AzampayBillPayAuth::base64UrlEncode(json_encode($claims + ['userId' => 'azampay', 'iat' => time(), 'exp' => time() + 120]));

        return "{$head}.{$body}.".AzampayBillPayAuth::base64UrlEncode(hash_hmac('sha256', "{$head}.{$body}", $secret, true));
    }

    /** Sends Data with Hash = hex(HMAC(secret, SHA-256(minified Data))). */
    private function billpay(string $path, array $data, ?string $hash = null, ?string $token = null): TestResponse
    {
        $json = json_encode(['Data' => $data], JSON_UNESCAPED_SLASHES);
        $minified = AzampayBillPayAuth::rawMember($json, 'Data');
        $body = json_encode(['Data' => $data, 'Hash' => $hash ?? hash_hmac('sha256', hash('sha256', $minified, true), self::SECRET)], JSON_UNESCAPED_SLASHES);

        return $this->raw("/api/v1/billers/azampay/{$path}", $body, $token ?? $this->jwt());
    }

    private function raw(string $uri, string $body, string $token): TestResponse
    {
        return $this->call('POST', $uri, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => "Bearer {$token}",
        ], $body);
    }

    private function lookup(string $reference, array $extra = [], ?string $token = null): TestResponse
    {
        return $this->billpay('name-lookup', $extra + [
            'BillIdentifier' => $reference, 'Currency' => 'TZS', 'Language' => 'en', 'Country' => 'Tanzania',
            'TimeStamp' => now()->toIso8601ZuluString(), 'AdditionalProperties' => (object) [], 'BillType' => 'Fees',
        ], token: $token);
    }

    private function pay(string $reference, int|float $amount, string $pg = 'PG-1', string $fsp = 'FSP-1'): TestResponse
    {
        return $this->billpay('payment', [
            'FspReferenceId' => $fsp, 'PgReferenceId' => $pg, 'Amount' => $amount, 'BillIdentifier' => $reference,
            'PaymentDesc' => 'School fees', 'FspCode' => 'AZAMPESA', 'Country' => 'Tanzania',
            'TimeStamp' => now()->subMinute()->toIso8601ZuluString(), 'BillType' => 'Fees', 'AdditionalProperties' => (object) [],
        ]);
    }

    private function invoiceWithControl(string $customerId, int $amount, array $extra = []): array
    {
        return $this->getJson($this->url('invoices/'.$this->invoice($customerId, $amount, $extra)['id']))->json('data');
    }

    public function test_token_and_hash_are_required(): void
    {
        $customer = $this->customer();

        $this->lookup($customer['account_number'], token: $this->jwt([], 'wrong-secret'))
            ->assertStatus(401)->assertJsonPath('StatusCode', 6)->assertJsonPath('Status', 'Failure');
        $this->lookup($customer['account_number'], token: $this->jwt(['iat' => time() - 600, 'exp' => time() - 480]))->assertStatus(401);
        $this->billpay('name-lookup', ['BillIdentifier' => $customer['account_number']], hash: str_repeat('0', 64))
            ->assertStatus(401)->assertJsonPath('Message', 'Hash verification failed.');

        config(['nguzopay.payments.azampay_billpay.secret' => null]);
        $this->lookup($customer['account_number'])->assertStatus(401);

        // Every call is logged with why it was refused.
        $this->assertSame(4, BillerCall::where('biller', 'azampay')->count());
        $this->assertSame('hash mismatch', BillerCall::where('biller', 'azampay')->orderBy('id')->skip(2)->first()->result_message);
    }

    public function test_name_lookup_returns_the_payer_and_amount_owed(): void
    {
        $customer = $this->customer(['name' => 'Feza Nursery']);
        $invoice = $this->invoiceWithControl($customer['id'], 90_000);

        $this->lookup($invoice['control_number'])->assertOk()
            ->assertJsonPath('Name', 'Feza Nursery')
            ->assertJsonPath('BillAmount', 90000)
            ->assertJsonPath('BillIdentifier', $invoice['control_number'])
            ->assertJsonPath('Status', 'Success')
            ->assertJsonPath('StatusCode', 0);

        $this->lookup($customer['account_number'])->assertJsonPath('BillAmount', 90000)->assertJsonPath('StatusCode', 0);
        $this->lookup('10010000000')->assertOk()->assertJsonPath('StatusCode', 1);
        $this->lookup($invoice['control_number'], ['Currency' => 'USD'])->assertJsonPath('StatusCode', 7);

        $this->assertSame(['inquiry', '0'], [BillerCall::first()->kind, BillerCall::first()->result_code]);
    }

    public function test_payment_records_once_and_a_replay_returns_the_same_receipt(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoiceWithControl($customer['id'], 10_000);

        $first = $this->pay($invoice['control_number'], 10_000)->assertOk()
            ->assertJsonPath('StatusCode', 0)->assertJsonPath('Status', 'Success');
        $receipt = $first->json('MerchantReferenceId');

        $payment = Payment::sole();
        $this->assertSame(['azampay_billpay', 'PG-1', 'FSP-1', $receipt, 100], [
            $payment->provider, $payment->provider_reference, $payment->details['fsp_reference'], $payment->receipt_number, $payment->provider_fee,
        ]);
        $this->getJson($this->url("invoices/{$invoice['id']}"))->assertJsonPath('data.status', 'paid');
        $this->getJson($this->url('payments'))->assertJsonPath('data.0.method_label', 'Azampay Bill Pay · AZAMPESA');

        // Azampay retries after a timeout: same receipt, nothing booked twice.
        $this->pay($invoice['control_number'], 10_000)->assertJsonPath('StatusCode', 0)->assertJsonPath('MerchantReferenceId', $receipt);
        // The same references with other details are refused.
        $this->pay($invoice['control_number'], 9_000)->assertJsonPath('StatusCode', 5);
        $this->pay($invoice['control_number'], 10_000, 'PG-2', 'FSP-1')->assertJsonPath('StatusCode', 5);
        $this->assertSame(1, Payment::count());

        // A new payment on a paid bill is refused.
        $this->pay($invoice['control_number'], 10_000, 'PG-3', 'FSP-3')->assertJsonPath('StatusCode', 3);
        $this->lookup($invoice['control_number'])->assertJsonPath('StatusCode', 3);

        // Status check by our receipt number.
        $status = fn (string $ref) => $this->raw('/api/v1/billers/azampay/status-check', json_encode(['MerchantReferenceId' => $ref]), $this->jwt());
        $status($receipt)->assertOk()->assertJsonPath('StatusCode', 0)->assertJsonPath('MerchantReferenceId', $receipt);
        $status('0000')->assertJsonPath('StatusCode', 1);

        $this->assertSame('payment', BillerCall::where('kind', 'payment')->first()->kind);
        $this->assertSame('status', BillerCall::latest('id')->first()->kind);
        $this->assertLedgerBalanced();
    }

    public function test_amount_rules_follow_the_bill(): void
    {
        $customer = $this->customer();
        $exact = $this->invoiceWithControl($customer['id'], 30_000, ['allow_partial' => false]);
        $partial = $this->invoiceWithControl($customer['id'], 50_000, ['min_amount' => 20_000]);

        $this->pay($exact['control_number'], 29_000, 'PG-A', 'FSP-A')->assertJsonPath('StatusCode', 4);
        $this->pay($partial['control_number'], 5_000, 'PG-B', 'FSP-B')->assertJsonPath('StatusCode', 4);
        $this->pay($partial['control_number'], 100.5, 'PG-C', 'FSP-C')->assertJsonPath('StatusCode', 4);
        $this->pay($partial['control_number'], 20_000, 'PG-D', 'FSP-D')->assertJsonPath('StatusCode', 0);
        // Account numbers take any amount above the floor, oldest invoice first.
        $this->pay($customer['account_number'], 500, 'PG-E', 'FSP-E')->assertJsonPath('StatusCode', 4);
        $this->pay($customer['account_number'], 30_000, 'PG-F', 'FSP-F')->assertJsonPath('StatusCode', 0);

        $this->assertSame(2, Payment::count());
        $this->getJson($this->url("invoices/{$exact['id']}"))->assertJsonPath('data.status', 'paid');
        $this->assertLedgerBalanced();
    }

    public function test_invoice_page_tells_payers_about_azampay_once_bill_pay_is_live(): void
    {
        $customer = $this->customer();
        $invoice = $this->getJson($this->url('invoices/'.$this->invoice($customer['id'], 5_000)['id']))->json('data');
        $token = basename(parse_url($invoice['public_url'], PHP_URL_PATH));

        $this->getJson("/api/v1/public/invoices/{$token}")->assertJsonPath('data.invoice.azampay_bill_pay', true);
        config(['nguzopay.payments.azampay_billpay.secret' => null]);
        $this->getJson("/api/v1/public/invoices/{$token}")->assertJsonPath('data.invoice.azampay_bill_pay', false);
    }
}
