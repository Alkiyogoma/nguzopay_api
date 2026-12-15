<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Jobs\InitiatePaymentAttempt;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Collections\Providers\BankCheckout;
use App\Domain\Platform\Models\AuditLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use LogicException;

class AzampayBankCheckoutTest extends CollectionsTestCase
{
    private const OTP = '483920';

    private string $privateKey = '';

    protected function setUp(): void
    {
        parent::setUp();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $this->privateKey);

        config([
            'nguzopay.payments.azampay.app_name' => 'nguzopay',
            'nguzopay.payments.azampay.client_id' => 'client-1',
            'nguzopay.payments.azampay.client_secret' => 'secret-1',
            'nguzopay.payments.azampay.api_key' => 'az-api-key',
            'nguzopay.payments.azampay.public_key' => openssl_pkey_get_details($key)['key'],
            'nguzopay.payments.azampay.bank_checkout' => true,
        ]);
    }

    private function fake(array|\Closure|null $checkout = null): void
    {
        Http::fake([
            'authenticator-sandbox.azampay.co.tz/*' => Http::response(['data' => ['accessToken' => 'jwt-1', 'expire' => now()->addHour()->toIso8601String()], 'success' => true]),
            'sandbox.azampay.co.tz/azampay/bank/checkout' => $checkout instanceof \Closure ? $checkout : Http::response($checkout ?? ['transactionId' => 'az-bank-1', 'message' => 'Request in progress', 'success' => true]),
        ]);
    }

    private function bankPay(array $data): TestResponse
    {
        return $this->postJson($this->url('payment-intents/bank'), $data + [
            'phone' => '0712345678', 'bank' => 'crdb', 'account_number' => '0152 2345 67890', 'otp' => self::OTP,
        ]);
    }

    private function bankCallback(string $attemptId, string $status = 'success', string $amount = '40000'): void
    {
        $body = ['message' => 'Done', 'user' => 'u', 'password' => 'p', 'clientId' => 'client-1', 'transactionstatus' => $status, 'operator' => 'CRDB',
            'reference' => 'AZ-B-REF', 'externalreference' => 'AZ-B-EXT', 'utilityref' => $attemptId, 'amount' => $amount, 'transid' => 'T-1', 'msisdn' => '255712345678', 'mnoreference' => 'M-1'];
        openssl_sign($body['utilityref'].$body['externalreference'].$body['transactionstatus'].$body['operator'], $sig, $this->privateKey, OPENSSL_ALGO_SHA256);

        $this->postJson('/api/v1/webhooks/azampay', $body + ['signature' => base64_encode($sig)])->assertOk();
    }

    /** The one-time code must not appear anywhere we keep data. */
    private function assertOtpNotStored(): void
    {
        foreach (['payment_intents', 'payment_attempts', 'audit_logs', 'inbound_events', 'payments', 'jobs'] as $table) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString(self::OTP, json_encode($row), "OTP found in {$table}");
            }
        }
    }

    public function test_debit_is_sent_now_with_the_code_and_never_stored(): void
    {
        Queue::fake([InitiatePaymentAttempt::class]);
        $this->fake();
        $customer = $this->customer(['name' => 'Asha Mussa']);
        $invoice = $this->invoice($customer['id'], 40_000);

        $intent = $this->bankPay(['invoice_id' => $invoice['id'], 'amount' => 40_000])->assertCreated()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.channel', 'bank')
            ->assertJsonPath('data.bank', 'crdb')
            ->assertJsonPath('data.payer_account', '•••••••••7890')
            ->json('data');

        $attempt = PaymentAttempt::sole();
        $this->assertSame('az-bank-1', $attempt->provider_reference);
        Queue::assertNotPushed(InitiatePaymentAttempt::class); // sent inside the request, not by the queue
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/azampay/bank/checkout')
            && $r->header('Authorization')[0] === 'Bearer jwt-1'
            && $r['amount'] === '40000'
            && $r['currencyCode'] === 'TZS'
            && $r['merchantAccountNumber'] === '0152234567890'
            && $r['merchantMobileNumber'] === '255712345678'
            && $r['merchantName'] === 'Asha Mussa'
            && $r['otp'] === self::OTP
            && $r['provider'] === 'CRDB'
            && $r['referenceId'] === $attempt->id);

        $this->bankCallback($attempt->id);

        $payment = Payment::sole();
        $this->assertSame(['bank', 'CRDB', '•••••••••7890'], [$payment->channel, $payment->details['bank'], $payment->details['account']]);
        $this->getJson($this->url("payment-intents/{$intent['id']}"))->assertJsonPath('data.status', 'succeeded');
        $this->getJson($this->url("invoices/{$invoice['id']}"))->assertJsonPath('data.status', 'paid');
        $this->getJson($this->url('payments?method=bank'))->assertJsonCount(1, 'data')->assertJsonPath('data.0.method_label', 'CRDB account');
        $this->getJson($this->url('payments?method=mobile_money'))->assertJsonCount(0, 'data');

        $this->assertOtpNotStored();
        $this->assertLedgerBalanced();
    }

    public function test_declined_debit_fails_and_cannot_be_retried_without_a_new_code(): void
    {
        $this->fake(['message' => 'Invalid OTP', 'success' => false]);
        $customer = $this->customer();

        $intent = $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000])->assertUnprocessable()
            ->assertJsonPath('code', 'payment_failed')->assertJsonPath('message', 'Azampay: Invalid OTP')
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.failure_reason', 'Azampay: Invalid OTP')->json('data');

        $this->postJson($this->url("payment-intents/{$intent['id']}/retry"))->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame(1, PaymentAttempt::count());
    }

    public function test_timeout_waits_for_the_callback_and_is_never_resent(): void
    {
        $debits = 0;
        $this->fake(function () use (&$debits) {
            $debits++;
            throw new ConnectionException('timeout');
        });
        $customer = $this->customer();

        $intent = $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000, 'idempotency_key' => 'k-1'])
            ->assertJsonPath('data.status', 'processing')->json('data');
        $this->assertSame('ambiguous', PaymentAttempt::sole()->error_kind);

        // The same key returns the same request and sends nothing again.
        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000, 'idempotency_key' => 'k-1'])->assertOk()->assertJsonPath('data.id', $intent['id']);
        $this->assertSame(1, $debits); // the debit went out once

        $this->bankCallback(PaymentAttempt::sole()->id, 'success', '20000');
        $this->assertSame(1, Payment::count());
    }

    public function test_input_is_checked_and_the_feature_can_be_off(): void
    {
        $this->fake();
        $customer = $this->customer();

        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000, 'bank' => 'abc'])->assertJsonValidationErrors('bank');
        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000, 'account_number' => '12ab'])->assertJsonValidationErrors('account_number');
        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000, 'otp' => '12'])->assertJsonValidationErrors('otp');

        config(['nguzopay.payments.azampay.bank_checkout' => false]);
        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000])->assertJsonValidationErrors('bank');
        Http::assertNothingSent();
        $this->assertSame(0, PaymentIntent::count());
    }

    public function test_payer_pays_from_the_public_invoice_page(): void
    {
        $this->fake();
        $customer = $this->customer();
        $invoice = $this->getJson($this->url('invoices/'.$this->invoice($customer['id'], 60_000, ['min_amount' => 10_000])['id']))->json('data');
        $token = basename(parse_url($invoice['public_url'], PHP_URL_PATH));

        $this->getJson("/api/v1/public/invoices/{$token}")->assertJsonPath('data.invoice.bank_checkout', true);

        $body = ['amount' => 5_000, 'phone' => '0754111222', 'bank' => 'nmb', 'account_number' => '20110012345', 'otp' => self::OTP];
        $this->postJson("/api/v1/public/invoices/{$token}/bank-payments", $body)->assertJsonValidationErrors('amount'); // below the minimum

        $paid = $this->postJson("/api/v1/public/invoices/{$token}/bank-payments", ['amount' => 25_000] + $body)->assertCreated()
            ->assertJsonPath('data.status', 'processing')->assertJsonPath('data.bank', 'NMB')->assertJsonPath('data.account', '•••••••2345')
            ->assertJsonMissingPath('data.payer_phone')->json('data');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/azampay/bank/checkout') && $r['provider'] === 'NMB');

        $this->bankCallback(PaymentAttempt::sole()->id, 'success', '25000');
        $this->getJson("/api/v1/public/invoices/{$token}/bank-payments/{$paid['id']}")
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.receipt_url', fn ($url) => str_contains((string) $url, '/r/'));
        $this->getJson("/api/v1/public/invoices/{$token}")->assertJsonPath('data.invoice.balance', 35_000);

        // A request made by staff is not visible through the public page.
        $staff = $this->bankPay(['invoice_id' => $invoice['id'], 'amount' => 10_000])->json('data');
        $this->getJson("/api/v1/public/invoices/{$token}/bank-payments/{$staff['id']}")->assertNotFound();

        config(['nguzopay.payments.azampay.bank_checkout' => false]);
        $this->getJson("/api/v1/public/invoices/{$token}")->assertJsonPath('data.invoice.bank_checkout', false);
        $this->assertOtpNotStored();
    }

    public function test_bank_checkout_object_cannot_be_serialised_or_dumped(): void
    {
        $checkout = new BankCheckout('crdb', '0152234567890', self::OTP);

        $this->assertStringNotContainsString(self::OTP, print_r($checkout, true));
        $this->expectException(LogicException::class);
        serialize($checkout);
    }

    public function test_audit_log_records_the_masked_account_only(): void
    {
        $this->fake();
        $customer = $this->customer();
        $this->bankPay(['customer_id' => $customer['id'], 'amount' => 20_000]);

        $log = AuditLog::where('action', 'payment_intent.created')->latest('id')->first();
        $this->assertSame('•••••••••7890', $log->properties['account'] ?? null);
    }
}
