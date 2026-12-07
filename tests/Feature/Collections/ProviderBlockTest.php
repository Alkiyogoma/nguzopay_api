<?php

namespace Tests\Feature\Collections;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Notifications\ProviderAccessChanged;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Models\AuditLog;
use Illuminate\Support\Facades\Notification;

/** P1-1: NGUZO switches a provider off for one business, and back on. */
class ProviderBlockTest extends CollectionsTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = User::factory()->admin()->withTwoFactor()->create(['name' => 'Ops Admin']);
    }

    private function admin(string $path, array $body = [])
    {
        $this->signIn($this->admin);

        return $this->postJson("/api/v1/admin/businesses/{$this->business->id}/{$path}", $body);
    }

    private function row(array $rows, string $code): array
    {
        return collect($rows)->firstWhere('code', $code);
    }

    public function test_blocking_needs_a_reason_and_the_password(): void
    {
        $this->admin('providers/mock/block', ['confirm_password' => 'password123'])->assertJsonValidationErrors('reason');
        $this->admin('providers/mock/block', ['reason' => 'Fraud review'])->assertJsonValidationErrors('confirm_password');
        $this->assertSame(0, ProviderConnection::whereNotNull('blocked_at')->count());
    }

    public function test_a_blocked_provider_refuses_new_payments_and_the_business_is_told(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer['id'], 50_000);

        $res = $this->admin('providers/mock/block', ['reason' => 'Chargeback review', 'confirm_password' => 'password123'])->assertOk();
        $mock = $this->row($res->json('data'), 'mock');
        $this->assertTrue($mock['blocked']);
        $this->assertSame('Chargeback review', $mock['blocked_reason']);
        $this->assertSame('Ops Admin', $mock['blocked_by']['name']);
        $this->assertSame(1, collect($res->json('summary'))->firstWhere('key', 'blocked')['value']);

        Notification::assertSentTo($this->owner, ProviderAccessChanged::class, fn ($n) => $n->blocked && $n->provider === 'mock' && $n->reason === 'Chargeback review');
        $this->assertDatabaseHas('audit_logs', ['action' => 'provider.blocked', 'business_id' => $this->business->id, 'user_id' => $this->admin->id]);

        // The business can't send a prompt through it, nor switch it back on itself.
        $this->signIn($this->owner);
        $this->requestPayment(['invoice_id' => $invoice['id'], 'amount' => 50_000, 'provider' => 'mock'])->assertUnprocessable()->assertJsonMissingValidationErrors('amount');
        $this->putJson($this->url('providers/mock'), ['mode' => 'platform'])->assertUnprocessable();
        $this->assertStringContainsString('Chargeback review', $this->row($this->getJson($this->url('providers'))->json('data'), 'mock')['message']);
    }

    public function test_blocking_twice_is_refused(): void
    {
        $this->admin('providers/mock/block', ['reason' => 'Fraud review', 'confirm_password' => 'password123'])->assertOk();
        $this->admin('providers/mock/block', ['reason' => 'Again please', 'confirm_password' => 'password123'])->assertJsonValidationErrors('provider');
    }

    public function test_unblocking_restores_the_business_choice(): void
    {
        // The business had switched Snippe off itself; a block and unblock must not switch it on.
        $this->putJson($this->url('providers/snippe'), ['mode' => 'off'])->assertOk();
        $this->admin('providers/snippe/block', ['reason' => 'Fraud review', 'confirm_password' => 'password123'])->assertOk();
        $this->admin('providers/mock/block', ['reason' => 'Fraud review', 'confirm_password' => 'password123'])->assertOk();

        $res = $this->admin('providers/mock/unblock', ['note' => 'Cleared', 'confirm_password' => 'password123'])->assertOk();
        $this->assertSame([false, true], [$this->row($res->json('data'), 'mock')['blocked'], $this->row($res->json('data'), 'mock')['active']]);

        $res = $this->admin('providers/snippe/unblock', ['confirm_password' => 'password123'])->assertOk();
        $this->assertSame(['off', false], [$this->row($res->json('data'), 'snippe')['mode'], $this->row($res->json('data'), 'snippe')['active']]);

        $log = AuditLog::where('action', 'provider.unblocked')->where('properties->provider', 'mock')->first();
        $this->assertSame(['Cleared', 'Fraud review'], [$log->properties['note'], $log->properties['was_reason']]);
        Notification::assertSentTo($this->owner, ProviderAccessChanged::class, fn ($n) => ! $n->blocked && $n->provider === 'mock');
    }

    public function test_unblocking_a_provider_that_is_not_blocked_is_refused(): void
    {
        $this->admin('providers/mock/unblock', ['confirm_password' => 'password123'])->assertJsonValidationErrors('provider');
    }

    public function test_the_platform_list_shows_current_blocks_with_filters(): void
    {
        $this->admin('providers/mock/block', ['reason' => 'Chargeback review', 'confirm_password' => 'password123'])->assertOk();
        $this->admin('providers/snippe/block', ['reason' => 'Unusual volume', 'confirm_password' => 'password123'])->assertOk();

        $all = $this->getJson('/api/v1/admin/provider-blocks')->assertOk();
        $this->assertSame(2, $all->json('meta.total'));
        $this->assertSame(1, collect($all->json('summary'))->firstWhere('key', 'businesses')['value']);

        $this->assertSame(['snippe'], collect($this->getJson('/api/v1/admin/provider-blocks?provider=snippe')->json('data'))->pluck('provider')->all());
        $this->assertSame(['mock'], collect($this->getJson('/api/v1/admin/provider-blocks?q=chargeback')->json('data'))->pluck('provider')->all());
        $this->assertSame(2, $this->getJson('/api/v1/admin/provider-blocks?q='.$this->business->code)->json('meta.total'));
    }

    public function test_merchants_cannot_block_or_list_blocks(): void
    {
        $this->signIn($this->owner);
        $this->postJson("/api/v1/admin/businesses/{$this->business->id}/providers/mock/block", ['reason' => 'Nope nope', 'confirm_password' => 'password123'])->assertForbidden();
        $this->getJson('/api/v1/admin/provider-blocks')->assertForbidden();
    }

    public function test_the_admin_view_shows_last_30_days_use(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer['id'], 20_000);
        $intent = $this->requestPayment(['invoice_id' => $invoice['id'], 'amount' => 20_000, 'provider' => 'mock'])->assertCreated()->json('data');
        $this->simulate($intent['id'])->assertOk();

        $this->signIn($this->admin);
        $mock = $this->row($this->getJson("/api/v1/admin/businesses/{$this->business->id}/providers")->assertOk()->json('data'), 'mock');
        $this->assertSame([1, 20_000], [$mock['payments_30d'], $mock['amount_30d']]);
        $this->assertNotNull($mock['last_payment_at']);
    }
}
