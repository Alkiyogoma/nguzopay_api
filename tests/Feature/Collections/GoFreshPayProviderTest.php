<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Collections\Providers\GoFreshPayCardProvider;
use App\Domain\Collections\Providers\GoFreshPayProvider;
use App\Domain\Collections\Providers\InvalidNotification;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * GoFreshPay / Moko Afrika — DRC MM + hosted card (D-050).
 */
class GoFreshPayProviderTest extends CollectionsTestCase
{
    private const MM_MERCHANT = 'moko-merchant-1';

    private const MM_SECRET = 'moko-secret-1';

    private const CARD_API_KEY = 'card-api-key';

    private const CARD_API_SECRET = 'card-api-secret';

    private const CARD_CB_SECRET = 'card-callback-secret';

    private const AES_KEY = 'abcdef0123456789'; // 16 bytes, hex-like but literal

    private const HMAC_KEY = 'webhook-hmac-key';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'nguzopay.payments.providers' => ['mock', 'gofreshpay', 'gofreshpay_card'],
            'nguzopay.payments.gofreshpay' => [
                'mm_base_url' => 'https://api.gofreshpay.com',
                'card_base_url' => 'https://uc-test.card.gofreshpay.com',
                'mm_merchant_id' => self::MM_MERCHANT,
                'mm_merchant_secrete' => self::MM_SECRET,
                'card_api_key' => self::CARD_API_KEY,
                'card_api_secret' => self::CARD_API_SECRET,
                'card_callback_secret' => self::CARD_CB_SECRET,
                'mm_aes_key' => '',
                'mm_hmac_key' => '',
                'timeout' => 5,
                'fallback_email' => 'merchant@nguzopay.test',
                'currencies' => ['CDF', 'USD'],
                'operators' => ['mpesa', 'orange', 'airtel', 'afrimoney'],
                'payouts_enabled' => false,
                'webhook_tolerance_seconds' => 600,
                'card_webhook_tolerance_seconds' => 300,
                'card_min_amount' => ['USD' => 100, 'CDF' => 50000],
                'mm_min_amount' => ['CDF' => 100, 'USD' => 100],
            ],
            'nguzopay.payments.webhook_base_url' => 'https://api.nguzopay.test',
        ]);
    }

    private function drcIntent(array $overrides = []): PaymentIntent
    {
        $customer = new \App\Domain\Billing\Models\Customer();
        $customer->forceFill([
            'id' => (string) \Illuminate\Support\Str::ulid(),
            'business_id' => $this->business->id,
            'name' => 'Jean Kabala',
            'email' => 'jean@example.cd',
            'phone' => '255700000000', // The customer's stored TZ phone is irrelevant for DRC payments.
            'reference' => 'C-'.random_int(1000, 9999),
        ])->save();

        $intent = new PaymentIntent();
        $intent->forceFill(array_merge([
            'id' => (string) \Illuminate\Support\Str::ulid(),
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'amount' => 5000,
            'operator' => MobileOperator::Mpesa->value,
            'payer_phone' => '243970000000',
            'currency' => 'CDF',
            'status' => 'pending',
            'channel' => 'mobile_money',
        ], $overrides));
        $intent->save();

        return $intent->fresh(['customer', 'business']);
    }

    private function attemptFor(PaymentIntent $intent, string $providerCode = 'gofreshpay'): PaymentAttempt
    {
        $attempt = new PaymentAttempt();
        $attempt->forceFill([
            'id' => (string) \Illuminate\Support\Str::ulid(),
            'payment_intent_id' => $intent->id,
            'provider' => $providerCode,
            'status' => 'pending',
        ])->save();
        $attempt->setRelation('intent', $intent);

        return $attempt;
    }

    // ────────── MM: Collection (debit) ──────────

    public function test_mm_debit_sends_moko_body_shape(): void
    {
        Http::fake(['api.gofreshpay.com/*' => Http::response([
            'Status' => 'Success',
            'Comment' => 'Transaction Received Successfully',
            'Reference' => 'order_001',
            'Customer_Number' => '243970000000',
            'Amount' => 5000.0,
            'Currency' => 'CDF',
            'Transaction_id' => 'PDxK3mN09vR2qL7y26wPz',
        ])]);

        $intent = $this->drcIntent();
        $attempt = $this->attemptFor($intent);

        $result = app(GoFreshPayProvider::class)->initiate($attempt, $intent);

        $this->assertSame(IntentStatus::Processing, $result->status);
        $this->assertSame('PDxK3mN09vR2qL7y26wPz', $result->providerReference);

        Http::assertSent(function (HttpRequest $req) use ($attempt) {
            return $req->url() === 'https://api.gofreshpay.com/api/v1/gateway'
                && $req['merchant_id'] === self::MM_MERCHANT
                && $req['merchant_secrete'] === self::MM_SECRET
                && $req['action'] === 'debit'
                && $req['method'] === 'mpesa'
                && $req['currency'] === 'CDF'
                && $req['customer_number'] === '243970000000'
                && $req['reference'] === $attempt->id
                && $req['callback_url'] === 'https://api.nguzopay.test/api/v1/webhooks/gofreshpay';
        });
    }

    public function test_mm_debit_rejects_wrong_currency_and_missing_operator(): void
    {
        $provider = app(GoFreshPayProvider::class);

        $tzIntent = $this->drcIntent(['currency' => 'TZS']);
        $result = $provider->initiate($this->attemptFor($tzIntent), $tzIntent);
        $this->assertSame(IntentStatus::Failed, $result->status);
        $this->assertStringContainsString('TZS', (string) $result->message);

        $noOp = $this->drcIntent(['operator' => null]);
        $result = $provider->initiate($this->attemptFor($noOp), $noOp);
        $this->assertSame(IntentStatus::Failed, $result->status);
        $this->assertStringContainsString('payer network', (string) $result->message);
    }

    public function test_mm_debit_normalises_drc_phone_and_rejects_non_drc(): void
    {
        Http::fake(['api.gofreshpay.com/*' => Http::response([
            'Status' => 'Success', 'Transaction_id' => 'tx-1', 'Comment' => 'ok',
        ])]);

        $provider = app(GoFreshPayProvider::class);

        $withZero = $this->drcIntent(['payer_phone' => '0812345678']);
        $provider->initiate($this->attemptFor($withZero), $withZero);
        Http::assertSent(fn (HttpRequest $r) => $r['customer_number'] === '243812345678');

        $tzPhone = $this->drcIntent(['payer_phone' => '255712345678']);
        $result = $provider->initiate($this->attemptFor($tzPhone), $tzPhone);
        $this->assertSame(IntentStatus::Failed, $result->status);
        $this->assertStringContainsString('DRC numbers', (string) $result->message);
    }

    // ────────── MM: Webhook (plain + encrypted) ──────────

    public function test_mm_plain_webhook_is_accepted_and_parsed(): void
    {
        $intent = $this->drcIntent();
        $attempt = $this->attemptFor($intent);
        $attempt->provider_reference = 'PDxK3mN09vR2qL7y26wPz';

        $body = [
            'Status' => 'Success',
            'Trans_Status' => 'Successful',
            'Reference' => $attempt->id,
            'Transaction_id' => 'PDxK3mN09vR2qL7y26wPz',
            'PayDRC_Reference' => 'PDxK3mN09vR2qL7y26wPz',
            'Action' => 'debit',
            'Amount' => 5000.0,
            'Currency' => 'CDF',
            'Method' => 'mpesa',
            'Customer_Details' => '243970000000',
        ];

        $request = Request::create('/api/v1/webhooks/gofreshpay', 'POST', content: json_encode($body));
        $request->headers->set('Content-Type', 'application/json');

        $n = app(GoFreshPayProvider::class)->parseNotification($request);
        $this->assertSame(IntentStatus::Succeeded, $n->outcome);
        $this->assertSame($attempt->id, $n->attemptId);
        $this->assertSame('PDxK3mN09vR2qL7y26wPz', $n->providerReference);
        $this->assertSame(5000, $n->amount);
        $this->assertSame('CDF', $n->currency);
        $this->assertSame(MobileOperator::Mpesa, $n->operator);
    }

    public function test_mm_plain_webhook_refused_when_encryption_is_enabled(): void
    {
        config([
            'nguzopay.payments.gofreshpay.mm_aes_key' => self::AES_KEY,
            'nguzopay.payments.gofreshpay.mm_hmac_key' => self::HMAC_KEY,
        ]);

        $request = Request::create('/api/v1/webhooks/gofreshpay', 'POST', content: json_encode([
            'Status' => 'Success', 'Trans_Status' => 'Successful', 'Reference' => 'x', 'Action' => 'debit',
        ]));

        $this->expectException(InvalidNotification::class);
        app(GoFreshPayProvider::class)->parseNotification($request);
    }

    public function test_mm_encrypted_webhook_decrypted_and_verified(): void
    {
        config([
            'nguzopay.payments.gofreshpay.mm_aes_key' => self::AES_KEY,
            'nguzopay.payments.gofreshpay.mm_hmac_key' => self::HMAC_KEY,
        ]);

        $inner = [
            'Status' => 'Success',
            'Trans_Status' => 'Failed',
            'Reference' => 'order_001',
            'Transaction_id' => 'mok-id-1',
            'PayDRC_Reference' => 'mok-id-1',
            'Action' => 'debit',
            'Amount' => 5000.0,
            'Currency' => 'CDF',
            'Method' => 'orange',
            'Trans_Status_Description' => 'Insufficient balance',
        ];
        $json = json_encode($inner);
        // AES-128-CBC with IV == key, PKCS7 padding.
        $cipher = openssl_encrypt($json, 'AES-128-CBC', self::AES_KEY, OPENSSL_RAW_DATA, self::AES_KEY);
        $b64 = base64_encode($cipher);
        $signature = hash_hmac('sha256', $b64, self::HMAC_KEY);

        $envelope = json_encode(['data' => $b64]);
        $request = Request::create('/api/v1/webhooks/gofreshpay', 'POST', content: $envelope);
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('X-Signature', $signature);

        $n = app(GoFreshPayProvider::class)->parseNotification($request);
        $this->assertSame(IntentStatus::Failed, $n->outcome);
        $this->assertSame('Insufficient balance', $n->failureReason);
        $this->assertSame(MobileOperator::Orange, $n->operator);
    }

    public function test_mm_encrypted_webhook_rejected_on_bad_signature(): void
    {
        config([
            'nguzopay.payments.gofreshpay.mm_aes_key' => self::AES_KEY,
            'nguzopay.payments.gofreshpay.mm_hmac_key' => self::HMAC_KEY,
        ]);

        $cipher = openssl_encrypt('{"Trans_Status":"Successful"}', 'AES-128-CBC', self::AES_KEY, OPENSSL_RAW_DATA, self::AES_KEY);
        $envelope = json_encode(['data' => base64_encode($cipher)]);
        $request = Request::create('/api/v1/webhooks/gofreshpay', 'POST', content: $envelope);
        $request->headers->set('X-Signature', str_repeat('0', 64));

        $this->expectException(InvalidNotification::class);
        app(GoFreshPayProvider::class)->parseNotification($request);
    }

    // ────────── MM: Verify ──────────

    public function test_verify_matches_amount_and_currency_before_trusting(): void
    {
        $intent = $this->drcIntent(['amount' => 5000, 'currency' => 'CDF']);
        $attempt = $this->attemptFor($intent);
        $attempt->provider_reference = 'tx-1';

        Http::fake(['api.gofreshpay.com/*' => Http::response([
            'Status' => 'Success',
            'Trans_Status' => 'Successful',
            'Reference' => $attempt->id,
            'Transaction_id' => 'tx-1',
            'Action' => 'debit',
            'Amount' => 5000.0,
            'Currency' => 'CDF',
            'Method' => 'mpesa',
            'Customer_result' => '243970000000',
        ])]);

        $n = app(GoFreshPayProvider::class)->fetchStatus($attempt, $intent);
        $this->assertNotNull($n);
        $this->assertSame(IntentStatus::Succeeded, $n->outcome);
    }

    public function test_verify_rejects_amount_mismatch(): void
    {
        $intent = $this->drcIntent(['amount' => 5000, 'currency' => 'CDF']);
        $attempt = $this->attemptFor($intent);
        $attempt->forceFill(['provider_reference' => 'tx-1'])->save();

        Http::fake(['api.gofreshpay.com/*' => Http::response([
            'Status' => 'Success', 'Trans_Status' => 'Successful',
            'Reference' => $attempt->id, 'Transaction_id' => 'tx-1',
            'Action' => 'debit', 'Amount' => 1.0, 'Currency' => 'CDF', 'Method' => 'mpesa',
        ])]);

        $this->assertNull(app(GoFreshPayProvider::class)->fetchStatus($attempt, $intent));
    }

    // ────────── Card: Hosted checkout ──────────

    public function test_card_hosted_checkout_signs_hmac_and_returns_redirect(): void
    {
        Http::fake(['uc-test.card.gofreshpay.com/*' => Http::response([
            'status' => 'success',
            'data' => [
                'amount' => '1.00',
                'currency' => 'USD',
                'transaction_uuid' => 'FP-20260930-101530-a1b2c3d4-CD',
                'transaction_status' => 'PENDING',
                'links' => 'https://uc-test.card.gofreshpay.com/api/v1/payment/FP-x?sig=zzz',
            ],
        ])]);

        $intent = $this->drcIntent(['amount' => 100, 'currency' => 'USD']);
        $attempt = $this->attemptFor($intent);

        $result = app(GoFreshPayCardProvider::class)->initiate($attempt, $intent);
        $this->assertSame(IntentStatus::Processing, $result->status);
        $this->assertSame('FP-20260930-101530-a1b2c3d4-CD', $result->providerReference);
        $this->assertSame('https://uc-test.card.gofreshpay.com/api/v1/payment/FP-x?sig=zzz', $result->response['redirect_url'] ?? null);

        Http::assertSent(function (HttpRequest $req) {
            $hasHeaders = $req->header('X-API-Key')[0] === self::CARD_API_KEY
                && $req->header('X-Timestamp')[0] !== ''
                && strlen($req->header('X-Signature')[0]) === 64;
            $ts = $req->header('X-Timestamp')[0];
            $expected = hash_hmac('sha256', $req->body().$ts, self::CARD_API_SECRET);
            $sigMatches = hash_equals($expected, $req->header('X-Signature')[0]);

            return $hasHeaders && $sigMatches
                && $req->url() === 'https://uc-test.card.gofreshpay.com/api/v1/payment/orders';
        });
    }

    public function test_card_hosted_checkout_rejects_wrong_currency(): void
    {
        $intent = $this->drcIntent(['currency' => 'TZS']);
        $result = app(GoFreshPayCardProvider::class)->initiate($this->attemptFor($intent), $intent);
        $this->assertSame(IntentStatus::Failed, $result->status);
    }

    // ────────── Card: Webhook ──────────

    public function test_card_webhook_verifies_stripe_style_signature(): void
    {
        $body = [
            'status' => 'SUCCESS',
            'reference' => 'order-xyz',
            'amount' => '1.00',
            'currency' => 'USD',
            'decision' => 'ACCEPT',
            'transaction_uuid' => 'FP-x-y-z',
            'card_type' => 'Visa', 'card_last4' => '3172',
        ];
        $raw = json_encode($body);
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts.$raw, self::CARD_CB_SECRET);

        $request = Request::create('/api/v1/webhooks/gofreshpay_card', 'POST', content: $raw);
        $request->headers->set('Content-Type', 'application/json');
        $request->headers->set('X-FreshPay-Signature', "t={$ts},v1={$sig}");

        $n = app(GoFreshPayCardProvider::class)->parseNotification($request);
        $this->assertSame(IntentStatus::Succeeded, $n->outcome);
        $this->assertSame('FP-x-y-z', $n->providerReference);
        $this->assertSame('order-xyz', $n->attemptId);
        $this->assertSame(100, $n->amount, 'decimal amount converted to minor units');
    }

    public function test_card_webhook_rejects_stale_timestamp(): void
    {
        $body = ['status' => 'SUCCESS', 'reference' => 'r', 'transaction_uuid' => 't', 'amount' => '1.00', 'currency' => 'USD'];
        $raw = json_encode($body);
        $ts = (string) (time() - 3600);
        $sig = hash_hmac('sha256', $ts.$raw, self::CARD_CB_SECRET);

        $request = Request::create('/api/v1/webhooks/gofreshpay_card', 'POST', content: $raw);
        $request->headers->set('X-FreshPay-Signature', "t={$ts},v1={$sig}");

        $this->expectException(InvalidNotification::class);
        app(GoFreshPayCardProvider::class)->parseNotification($request);
    }

    public function test_card_cancellation_event_maps_to_cancelled(): void
    {
        // Documented as unsigned; our implementation still refuses a signed-but-wrong one but
        // accepts a plainly unsigned PAYMENT_CANCELLATION.
        $body = ['event_type' => 'PAYMENT_CANCELLATION', 'reference' => 'r-1', 'transaction_uuid' => 'FP-c', 'amount' => '1.00', 'currency' => 'USD'];
        $request = Request::create('/api/v1/webhooks/gofreshpay_card', 'POST', content: json_encode($body));

        $n = app(GoFreshPayCardProvider::class)->parseNotification($request);
        $this->assertSame(IntentStatus::Cancelled, $n->outcome);
    }

    // ────────── End-to-end webhook → inbound event (uses the shared route) ──────────

    // ────────── Controller: payment-intents accepts +243 for provider=gofreshpay ──────────

    public function test_payment_intents_accept_drc_phone_when_provider_is_gofreshpay(): void
    {
        Http::fake(['api.gofreshpay.com/*' => Http::response([
            'Status' => 'Success', 'Transaction_id' => 'tx-pi-1', 'Comment' => 'ok',
        ])]);

        $customer = $this->customer();

        // DRC phone is accepted and normalised to 243… on the stored intent.
        $this->postJson($this->url('payment-intents'), [
            'customer_id' => $customer['id'],
            'amount' => 5_000,
            'provider' => 'gofreshpay',
            'operator' => 'mpesa',
            'phone' => '0812345678',
        ])->assertCreated()->assertJsonPath('data.payer_phone', '243812345678');

        // The same number is rejected on a TZ-only provider.
        $this->postJson($this->url('payment-intents'), [
            'customer_id' => $customer['id'],
            'amount' => 5_000,
            'provider' => 'mock',
            'phone' => '0812345678',
        ])->assertUnprocessable()->assertJsonValidationErrors('phone');
    }

    public function test_mm_webhook_route_accepts_signed_plain_event(): void
    {
        $body = [
            'Status' => 'Success',
            'Trans_Status' => 'Successful',
            'Reference' => (string) \Illuminate\Support\Str::ulid(),
            'Transaction_id' => 'PD-xyz',
            'PayDRC_Reference' => 'PD-xyz',
            'Action' => 'debit',
            'Amount' => 1000.0,
            'Currency' => 'CDF',
            'Method' => 'orange',
        ];

        $response = $this->postJson('/api/v1/webhooks/gofreshpay', $body);

        $response->assertOk()->assertJson(['status' => 'accepted']);
        $this->assertSame(1, InboundEvent::where('provider', 'gofreshpay')->count());
        $event = InboundEvent::sole();
        $this->assertTrue($event->signature_ok);
        $this->assertSame('debit.successful', $event->event_type);
    }
}
