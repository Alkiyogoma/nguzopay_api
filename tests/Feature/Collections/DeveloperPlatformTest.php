<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Enums\StaffRole;
use App\Domain\Collections\Models\Payment;
use App\Domain\Developers\Models\ApiRequestLog;
use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Models\WebhookEndpoint;
use App\Domain\Developers\Services\ApiKeyService;
use App\Domain\Developers\Support\SafeUrl;
use App\Domain\Developers\Support\UnsafeUrl;
use App\Domain\Developers\Webhooks\Signature;
use App\Domain\Developers\Webhooks\WebhookSender;
use App\Domain\Identity\Models\User;
use App\Domain\Notifications\Models\SmsMessage;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/** P1 completion: outbound webhooks, signed API requests, API logs, SMS receipts/invoices, rate cards, sandbox. */
class DeveloperPlatformTest extends CollectionsTestCase
{
    private const HOOK = 'https://erp.school.example/nguzopay';

    protected function setUp(): void
    {
        parent::setUp();
        config(['nguzopay.webhooks.allow_private_targets' => true]);
        // Webhooks, keys and payouts need two-step verification on the account.
        $this->owner->forceFill(['two_factor_enabled' => true, 'phone' => '255700000099', 'phone_verified_at' => now()])->save();
        $this->signIn($this->owner);
    }

    /**
     * Create an API key with its webhook endpoint (one per key). The response carries
     * both `secret` (whsec_…) and `webhook_secret` — the test keeps `secret` as the whsec
     * for backwards compatibility with existing assertions.
     */
    private function endpoint(array $events = ['*'], ?string $url = null, string $name = 'School ERP'): array
    {
        $res = $this->postJson($this->url('api-keys'), [
            'confirm_password' => 'password123',
            'name' => $name,
            'scopes' => ['balance:read', 'payments:read'],
            'callback_url' => $url ?? self::HOOK,
            'webhook_description' => 'School ERP',
            'events' => $events,
        ])->assertCreated()->json();

        return [
            'data' => $res['data']['webhook'] + ['id' => $res['data']['webhook']['id']],
            'secret' => $res['webhook_secret'],
            'api_key_id' => $res['data']['id'],
        ];
    }

    private function paidInvoice(int $amount = 30_000, int $pay = 10_000): array
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer['id'], $amount);
        $intent = $this->requestPayment(['invoice_id' => $invoice['id'], 'amount' => $pay])->assertCreated()->json('data');
        $this->simulate($intent['id'])->assertOk();

        return [$customer, $invoice, $intent];
    }

    // ── Outbound webhooks ───────────────────────────────────────────

    public function test_payment_events_reach_the_endpoint_signed(): void
    {
        Http::fake([self::HOOK => Http::response(['ok' => true])]);
        $created = $this->endpoint();
        $secret = $created['secret'];
        $this->assertStringStartsWith('whsec_', $secret);
        $this->getJson($this->url('webhook-endpoints'))->assertOk()->assertJsonMissing(['secret' => $secret])->assertJsonPath('data.0.url', self::HOOK)->assertJsonPath('data.0.api_key.id', $created['api_key_id']);

        $this->paidInvoice(10_000, 10_000);

        $types = [];
        Http::assertSent(function (HttpRequest $r) use ($secret, &$types) {
            $body = $r->body();
            $this->assertTrue(Signature::verify($secret, $r->header('NguzoPay-Signature')[0], $body), 'signature must verify');
            $this->assertFalse(Signature::verify('whsec_wrong', $r->header('NguzoPay-Signature')[0], $body));
            $types[] = json_decode($body, true)['type'];

            return true;
        });
        // Order is not guaranteed (invoice.paid fires during allocation); receivers use each event's id.
        $this->assertEqualsCanonicalizing(['invoice.created', 'payment.succeeded', 'invoice.paid'], $types);

        $payment = WebhookDelivery::with('event')->get()->firstWhere('event.type', 'payment.succeeded');
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame(10_000, $payment->event->payload['amount']);
        $this->assertSame(Payment::value('receipt_number'), $payment->event->payload['receipt_number']);
        $this->assertSame(10_000, $payment->event->payload['invoices'][0]['amount']);
    }

    public function test_only_subscribed_events_are_sent_and_failures_are_sent(): void
    {
        Http::fake([self::HOOK => Http::response('ok')]);
        $this->endpoint(['payment_request.failed']);

        $customer = $this->customer();
        $intent = $this->requestPayment(['customer_id' => $customer['id'], 'amount' => 5_000])->json('data');
        $this->simulate($intent['id'], 'failure')->assertOk();

        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $r) => $r['type'] === 'payment_request.failed' && $r['data']['id'] === $intent['id'] && $r->header('NguzoPay-Event')[0] === 'payment_request.failed');
    }

    public function test_failed_deliveries_back_off_then_give_up_and_switch_the_endpoint_off(): void
    {
        $status = 503;
        Http::fake([self::HOOK => function () use (&$status) {
            return Http::response($status === 200 ? 'ok' : 'down', $status);
        }]);
        $this->endpoint(['invoice.created']);
        $this->invoice($this->customer()['id'], 5_000);

        $delivery = WebhookDelivery::sole();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame(503, $delivery->last_status_code);
        $this->assertTrue($delivery->next_attempt_at->between(now()->addSeconds(50), now()->addSeconds(70)));

        // Not due yet: the retry command leaves it alone.
        $this->artisan('nguzopay:webhooks:retry')->assertSuccessful();
        $this->assertSame(1, $delivery->refresh()->attempts);

        // Every remaining attempt fails: the delivery fails for good.
        $endpoint = WebhookEndpoint::sole();
        $endpoint->forceFill(['consecutive_failures' => WebhookSender::DISABLE_AFTER - 1])->save();
        for ($i = 0; $i < count(WebhookSender::BACKOFF_SECONDS); $i++) {
            WebhookDelivery::whereKey($delivery->id)->update(['next_attempt_at' => now()->subSecond()]);
            $this->artisan('nguzopay:webhooks:retry')->assertSuccessful();
        }
        $delivery->refresh();
        $this->assertSame('failed', $delivery->status);
        $this->assertSame(count(WebhookSender::BACKOFF_SECONDS) + 1, $delivery->attempts);
        $this->assertFalse($endpoint->refresh()->enabled);
        $this->assertNotNull($endpoint->disabled_reason);

        // Resend from the portal after fixing the receiver.
        $status = 200;
        $this->patchJson($this->url("webhook-endpoints/{$endpoint->id}"), ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->postJson($this->url("webhook-deliveries/{$delivery->id}/resend"))->assertStatus(202);
        $this->assertSame('succeeded', $delivery->refresh()->status);
        $this->getJson($this->url("webhook-endpoints/{$endpoint->id}/deliveries"))->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_test_event_reports_the_answer(): void
    {
        Http::fake([self::HOOK => Http::response('pong', 200)]);
        $id = $this->endpoint(['invoice.paid'])['data']['id'];

        $this->postJson($this->url("webhook-endpoints/{$id}/test"))->assertOk()
            ->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.event_type', 'ping')->assertJsonPath('data.response_excerpt', 'pong')
            ->assertJsonPath('data.attempts', 1);
        Http::assertSentCount(1);
    }

    public function test_failed_test_event_is_an_error_status(): void
    {
        Http::fake([self::HOOK => Http::response('down', 500)]);
        $id = $this->endpoint(['invoice.paid'])['data']['id'];

        $this->postJson($this->url("webhook-endpoints/{$id}/test"))->assertUnprocessable()
            ->assertJsonPath('code', 'webhook_ping_failed')->assertJsonPath('data.last_status_code', 500)
            ->assertJsonPath('data.event_type', 'ping');
    }

    public function test_webhook_urls_must_be_public_https(): void
    {
        config(['nguzopay.webhooks.allow_private_targets' => false]);

        foreach (['http://erp.example.com/hook', 'https://127.0.0.1/hook', 'https://10.1.2.3/hook', 'https://169.254.169.254/latest', 'https://[::1]/x', 'https://user:pw@8.8.8.8/x', 'https://8.8.8.8:22/x'] as $url) {
            try {
                SafeUrl::check($url);
                $this->fail("{$url} should be refused");
            } catch (UnsafeUrl) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame('8.8.8.8', SafeUrl::check('https://8.8.8.8/hook')['ip']);

        $this->postJson($this->url('api-keys'), [
            'confirm_password' => 'password123', 'name' => 'ERP', 'scopes' => ['balance:read'],
            'callback_url' => 'https://192.168.1.10/hook', 'events' => ['*'],
        ])->assertJsonValidationErrors('url');
    }

    public function test_webhooks_need_the_api_keys_permission_and_step_up(): void
    {
        $this->postJson($this->url('api-keys'), ['name' => 'ERP', 'scopes' => ['balance:read'], 'callback_url' => self::HOOK, 'events' => ['*']])
            ->assertStatus(422)->assertJsonValidationErrors('confirm_password');

        $support = User::factory()->create();
        $this->business->members()->create(['user_id' => $support->id, 'role' => StaffRole::Support, 'status' => 'active']);
        $this->signIn($support);
        $this->getJson($this->url('webhook-endpoints'))->assertForbidden();
        $this->getJson($this->url('api-logs'))->assertForbidden();
    }

    // ── Signed requests and API logs ────────────────────────────────

    private function apiKey(bool $requireSignature = false, array $scopes = ['balance:read', 'payments:write', 'invoices:read', 'sandbox:simulate']): array
    {
        [$key, $secret, $signing] = app(ApiKeyService::class)->create($this->business, 'ERP', $scopes, null, $this->owner, $requireSignature);
        $this->app['auth']->forgetGuards();

        return [$key, $secret, $signing];
    }

    private function signed(string $signing, string $method, string $uri, string $body = '', ?int $t = null): string
    {
        return Signature::header($signing, $t ?? time(), strtoupper($method).'.'.$uri.'.'.$body);
    }

    public function test_signed_requests_are_verified_once(): void
    {
        $customerId = $this->customer()['id'];
        [$key, $secret, $signing] = $this->apiKey(requireSignature: true);
        $this->assertStringStartsWith('np_sig_', $signing);
        $auth = ['Authorization' => "Bearer {$secret}"];

        $get = fn (array $headers) => $this->call('GET', '/api/v1/merchant/balance', [], [], [], $this->server($auth + $headers));

        $get([])->assertUnauthorized()->assertJsonPath('code', 'signature_required');

        $sig = $this->signed($signing, 'GET', '/api/v1/merchant/balance');
        $get(['NguzoPay-Signature' => $sig])->assertOk()->assertHeader('NguzoPay-Request-Id');
        $get(['NguzoPay-Signature' => $sig])->assertUnauthorized()->assertJsonPath('code', 'signature_replayed');

        $old = $this->signed($signing, 'GET', '/api/v1/merchant/balance', '', time() - 600);
        $get(['NguzoPay-Signature' => $old])->assertUnauthorized()->assertJsonPath('code', 'signature_expired');

        // The body is covered: a changed amount breaks the signature.
        $body = json_encode(['customer_id' => $customerId, 'amount' => 5000, 'phone' => '0712345678']);
        $sig = $this->signed($signing, 'POST', '/api/v1/merchant/payment-requests', $body);
        $tampered = str_replace('5000', '50', $body);
        $this->call('POST', '/api/v1/merchant/payment-requests', [], [], [], $this->server($auth + ['NguzoPay-Signature' => $sig]), $tampered)
            ->assertUnauthorized()->assertJsonPath('code', 'signature_invalid');
        $this->call('POST', '/api/v1/merchant/payment-requests', [], [], [], $this->server($auth + ['NguzoPay-Signature' => $sig]), $body)
            ->assertCreated();

        $this->assertTrue(ApiRequestLog::where('status', 201)->sole()->signed);
    }

    public function test_api_calls_are_logged_for_the_business_only(): void
    {
        [$key, $secret] = $this->apiKey();
        $this->getJson('/api/v1/merchant/balance', ['Authorization' => "Bearer {$secret}"])->assertOk();
        $this->getJson('/api/v1/merchant/customers', ['Authorization' => "Bearer {$secret}"])->assertForbidden();
        $this->getJson('/api/v1/merchant/balance', ['Authorization' => 'Bearer np_sk_nope'])->assertUnauthorized();

        $this->assertSame(3, ApiRequestLog::count());
        $this->signIn($this->owner);
        $res = $this->getJson($this->url('api-logs'))->assertOk()->assertJsonPath('meta.total', 2);
        $this->assertSame(['missing_scope', null], array_column($res->json('data'), 'error_code'));
        $this->assertSame($key->id, $res->json('data.0.api_key.id'));
        $this->getJson($this->url('api-logs?outcome=error'))->assertJsonPath('meta.total', 1);
        $this->assertSame(2, $res->json('summary.requests_24h'));
    }

    public function test_signing_secret_can_be_rolled_and_required(): void
    {
        [$key] = $this->apiKey();
        $this->signIn($this->owner);
        $this->patchJson($this->url("api-keys/{$key->id}"), ['require_signature' => true])->assertJsonValidationErrors('confirm_password');
        $this->patchJson($this->url("api-keys/{$key->id}"), ['require_signature' => true, 'confirm_password' => 'password123'])
            ->assertOk()->assertJsonPath('data.require_signature', true)->assertJsonPath('data.has_signing_secret', true);
        $new = $this->postJson($this->url("api-keys/{$key->id}/signing-secret"), ['confirm_password' => 'password123'])->assertOk()->json('signing_secret');
        $this->assertSame($new, $key->refresh()->signing_secret);
    }

    public function test_sandbox_keys_can_finish_mock_payments_and_read_invoices(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer['id'], 20_000);
        [, $secret] = $this->apiKey();
        $auth = ['Authorization' => "Bearer {$secret}"];

        $intent = $this->postJson('/api/v1/merchant/payment-requests', ['invoice_id' => $invoice['id'], 'amount' => 20_000, 'phone' => '0712345678'], $auth)->assertCreated()->json('data');
        $this->postJson("/api/v1/merchant/payment-requests/{$intent['id']}/simulate", ['outcome' => 'success'], $auth)->assertOk()->assertJsonPath('data.status', 'succeeded');
        $this->getJson('/api/v1/merchant/invoices?status=paid', $auth)->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $invoice['id']);
        $this->getJson("/api/v1/merchant/invoices/{$invoice['id']}", $auth)->assertOk()->assertJsonPath('data.amount_paid', 20_000);
    }

    // ── SMS receipts and invoices ───────────────────────────────────

    public function test_payments_text_a_receipt_from_the_business(): void
    {
        $this->paidInvoice(30_000, 10_000);

        $sms = SmsMessage::sole();
        $payment = Payment::sole();
        $this->assertSame('receipt', $sms->purpose);
        $this->assertSame('sent', $sms->status);
        $this->assertSame('NGUZOPAY', $sms->sender_id);
        $this->assertSame('255712345678', $sms->to);
        $this->assertStringContainsString('Tumepokea malipo TZS 10,000', $sms->body);
        $this->assertStringContainsString($payment->receipt_number, $sms->body);
        $this->assertStringContainsString('TZS 20,000', $sms->body); // invoice balance
        $this->assertStringContainsString('/r/', $sms->body);

        // English, and off.
        $this->putJson($this->url('notifications'), ['receipts' => false, 'invoices' => true, 'language' => 'en'])->assertOk()->assertJsonPath('data.language', 'en');
        $this->business->refresh();
        $this->paidInvoice(5_000, 5_000);
        $this->assertSame(1, SmsMessage::where('purpose', 'receipt')->count());
        $invoiceSms = SmsMessage::where('purpose', 'invoice')->sole();
        $this->assertStringContainsString('Invoice INV-', $invoiceSms->body);
        $this->assertStringContainsString('Pay with control number', $invoiceSms->body);

        // Resend on demand even with automatic receipts off.
        // The send runs inline so the operator sees the real result; tests
        // use the log driver, which counts as "sent" (200) rather than queued.
        $this->postJson($this->url('payments/'.Payment::latest('id')->value('id').'/send-receipt'))->assertOk()->assertJsonPath('data.to', '+255 7•• ••• 678')->assertJsonPath('data.driver', 'log');
        $this->getJson($this->url('sms-messages'))->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('summary.sent_30d', 3);
    }

    public function test_invoices_go_by_sms_on_request_and_need_a_phone(): void
    {
        $invoice = $this->invoice($this->customer()['id'], 15_000, ['send_sms' => true]);
        $this->assertSame(1, SmsMessage::where('purpose', 'invoice')->where('subject_id', $invoice['id'])->count());

        $this->postJson($this->url("invoices/{$invoice['id']}/send-sms"))->assertStatus(202);
        $this->assertSame(2, SmsMessage::where('purpose', 'invoice')->count());

        $noPhone = $this->invoice($this->customer(['phone' => null])['id'], 15_000);
        $this->postJson($this->url("invoices/{$noPhone['id']}/send-sms"))->assertJsonValidationErrors('phone');
    }

    public function test_an_approved_sender_id_is_used(): void
    {
        $this->business->senderIds()->create(['sender_id' => 'SHULE-BORA', 'status' => 'approved']);
        $this->paidInvoice(10_000, 10_000);

        $this->assertSame('SHULE-BORA', SmsMessage::sole()->sender_id);
    }

    // ── Rate cards ──────────────────────────────────────────────────

    public function test_the_most_specific_rate_card_sets_the_fee(): void
    {
        RateCard::create(['channel' => 'mobile_money', 'fee_bps' => 200, 'fee_fixed' => 0]);  // 2 %
        RateCard::create(['provider' => 'mock', 'fee_bps' => 100, 'fee_fixed' => 50]);        // 1 % + 50
        $this->paidInvoice(10_000, 10_000);
        $this->assertSame(150, Payment::sole()->platform_fee);
        $this->assertSame(9_850, Payment::sole()->net_amount);

        // A business override beats platform cards; a business card beats the override.
        $this->business->forceFill(['fee_bps' => 0, 'fee_fixed' => 0])->save();
        $this->paidInvoice(10_000, 10_000);
        $this->assertSame(0, Payment::latest('id')->first()->platform_fee);

        RateCard::create(['business_id' => $this->business->id, 'fee_bps' => 50, 'fee_fixed' => 0, 'min_fee' => 300]);
        $this->paidInvoice(10_000, 10_000);
        $this->assertSame(300, Payment::latest('id')->first()->platform_fee); // min fee
        $this->assertLedgerBalanced();

        $this->getJson($this->url('pricing'))->assertOk()->assertJsonPath('data.0.special', true)->assertJsonPath('data.0.example_fee', 500);
    }

    public function test_admins_manage_rate_cards(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->signIn($admin);

        $card = $this->postJson('/api/v1/admin/rate-cards', ['channel' => 'bank', 'provider' => 'crdb', 'fee_bps' => 0, 'fee_fixed' => 500, 'reason' => 'CRDB launch price', 'confirm_password' => 'password123'])
            ->assertCreated()->json('data');
        $this->postJson('/api/v1/admin/rate-cards', ['channel' => 'bank', 'provider' => 'crdb', 'fee_bps' => 10, 'fee_fixed' => 0, 'reason' => 'dup'])->assertJsonValidationErrors('provider');
        $this->postJson('/api/v1/admin/rate-cards', ['fee_bps' => 10, 'fee_fixed' => 0, 'min_fee' => 500, 'max_fee' => 100, 'reason' => 'x'])->assertJsonValidationErrors('max_fee');

        $this->getJson('/api/v1/admin/rate-cards/quote?provider=crdb&channel=bank&amount=200000')->assertOk()->assertJsonPath('data.fee', 500)->assertJsonPath('data.source', 'platform_card');
        $this->patchJson("/api/v1/admin/rate-cards/{$card['id']}", ['fee_fixed' => 700, 'reason' => 'New price'])->assertOk()->assertJsonPath('data.fee_fixed', 700);
        $this->deleteJson("/api/v1/admin/rate-cards/{$card['id']}", ['reason' => 'Gone'])->assertNoContent();
        $this->assertSame(0, RateCard::count());

        $this->signIn($this->owner);
        $this->getJson('/api/v1/admin/rate-cards')->assertForbidden();
    }

    // ── P1 exit test command ────────────────────────────────────────

    public function test_the_sandbox_run_passes_end_to_end_with_the_mock_provider(): void
    {
        Http::fake([self::HOOK => Http::response('ok')]);
        $this->endpoint(['payment.succeeded']);

        $this->artisan('nguzopay:sandbox:run', ['business' => $this->business->code, '--provider' => 'mock', '--amount' => 2500])
            ->expectsOutputToContain('P1 exit test passed.')
            ->assertSuccessful();

        $this->assertSame(2_500, Payment::sole()->amount);
        $this->assertLedgerBalanced();
    }

    /** @param array<string, string> $headers */
    private function server(array $headers): array
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }
}
