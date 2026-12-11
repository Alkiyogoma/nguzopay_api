<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Enums\StaffRole;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\SuspenseItem;
use App\Domain\Collections\Notifications\SuspenseAgeing;
use App\Domain\Collections\Services\SuspenseDesk;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerAccount;
use App\Domain\Ledger\Models\LedgerLine;
use App\Domain\Platform\Models\AuditLog;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;

/** P2-1 (D-049): money with no request goes to suspense; NGUZO resolves it with maker-checker. */
class SuspenseDeskTest extends CollectionsTestCase
{
    private User $maker;

    private User $checker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->maker = User::factory()->admin()->withTwoFactor()->create(['name' => 'Maker Admin']);
        $this->checker = User::factory()->admin()->withTwoFactor()->create(['name' => 'Checker Admin']);
    }

    /** A signed mock notification about money NguzoPay never asked for. */
    private function strayPayment(int $amount = 25_000, string $id = 'evt_stray', string $type = 'payment.succeeded', ?string $attemptId = null): TestResponse
    {
        $body = json_encode(['id' => $id, 'type' => $type, 'attempt_id' => $attemptId ?? '01JUNKNOWN0000000000000000', 'reference' => 'MP-'.$id, 'amount' => $amount]);
        $signature = hash_hmac('sha256', $body, (string) config('nguzopay.payments.mock.secret'));

        return $this->call('POST', '/api/v1/webhooks/mock', [], [], [], ['HTTP_X_MOCK_SIGNATURE' => $signature, 'CONTENT_TYPE' => 'application/json'], $body);
    }

    private function as(User $user): static
    {
        $this->signIn($user);

        return $this;
    }

    private function act(SuspenseItem $item, string $action, array $data = []): TestResponse
    {
        return $this->postJson("/api/v1/admin/suspense/{$item->id}/{$action}", $data + ['confirm_password' => 'password123']);
    }

    /** Credit-minus-debit on an account (liabilities and revenue grow with credits). */
    private function held(string $key): int
    {
        $id = LedgerAccount::where('key', $key)->value('id');

        return $id ? (int) LedgerLine::where('ledger_account_id', $id)->sum('credit') - (int) LedgerLine::where('ledger_account_id', $id)->sum('debit') : 0;
    }

    public function test_money_with_no_request_is_held_once_in_suspense(): void
    {
        $this->strayPayment()->assertOk();
        $this->strayPayment()->assertOk(); // the provider retries: same event, nothing new

        $item = SuspenseItem::sole();
        $this->assertSame('unmatched_payment', $item->kind);
        $this->assertTrue($item->holds_money);
        $this->assertSame(25_000, $item->amount);
        $this->assertSame('MP-evt_stray', $item->provider_reference);
        $this->assertStringContainsString($item->reference, InboundEvent::sole()->error);
        $this->assertSame(25_000, $this->held('suspense'));
        $this->assertLedgerBalanced();

        // Capturing the same event again (a replay job) returns the same item and books nothing.
        $again = app(SuspenseDesk::class)->capture('unmatched_payment', 'mock', 'again', ['amount' => 25_000], InboundEvent::sole());
        $this->assertSame($item->id, $again->id);
        $this->assertSame(25_000, $this->held('suspense'));

        // A failed payment nobody asked for is only logged.
        $this->strayPayment(5_000, 'evt_failed', 'payment.failed')->assertOk();
        $this->assertSame(1, SuspenseItem::count());
    }

    public function test_reversals_are_logged_against_the_payment(): void
    {
        $intent = $this->requestPayment(['customer_id' => $this->customer()['id'], 'amount' => 30_000])->json('data');
        $this->simulate($intent['id'])->assertOk();
        $attempt = PaymentAttempt::sole();

        $this->strayPayment(30_000, 'evt_rev', 'payment.reversed', $attempt->id)->assertOk();

        $item = SuspenseItem::sole();
        $this->assertSame('reversal', $item->kind);
        $this->assertFalse($item->holds_money);
        $this->assertSame(Payment::sole()->id, $item->payment_id);
        $this->assertSame($this->business->id, $item->business_id);
        $this->assertSame('needs_review', InboundEvent::latest('id')->value('status'));
    }

    public function test_assigning_to_an_invoice_needs_a_second_admin(): void
    {
        $customer = $this->customer();
        $invoice = $this->invoice($customer['id'], 25_000);
        $this->strayPayment()->assertOk();
        $item = SuspenseItem::sole();

        $this->as($this->maker);
        $this->act($item, 'propose', ['action' => 'assign', 'business_id' => $this->business->id, 'invoice_id' => $invoice['id'], 'note' => 'Parent called with the receipt'])
            ->assertOk()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.proposal.invoice_number', $invoice['number'])
            ->assertJsonPath('can.approve', false)->assertJsonPath('can.withdraw', true);

        // The maker cannot approve their own proposal.
        $this->act($item, 'approve')->assertUnprocessable();
        $this->assertSame(0, Payment::count());

        $this->as($this->checker);
        $res = $this->act($item, 'approve')->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolution', 'assigned')
            ->assertJsonPath('data.approved_by.name', 'Checker Admin');

        $payment = Payment::sole();
        $this->assertSame($this->business->id, $payment->business_id);
        $this->assertSame(25_000, $payment->amount);
        $this->assertSame('MP-evt_stray', $payment->provider_reference);
        $this->assertSame($payment->id, $res->json('data.payment.id'));
        $this->assertSame(InvoiceStatus::Paid, Invoice::find($invoice['id'])->status);
        $this->assertSame(0, $this->held('suspense'));
        $this->assertLedgerBalanced();

        $actions = collect($res->json('history'))->pluck('action')->all();
        $this->assertSame(['suspense.created', 'suspense.proposed', 'suspense.assigned'], $actions);
    }

    public function test_assign_rules(): void
    {
        $this->strayPayment()->assertOk();
        $item = SuspenseItem::sole();
        $this->as($this->maker);

        // Business required; invoice must be that business's.
        $this->act($item, 'propose', ['action' => 'assign', 'note' => 'No business'])->assertJsonValidationErrors('business_id');
        $other = $this->businessWith(User::factory()->create(), StaffRole::Owner, ['status' => 'active']);
        $this->signIn($this->owner);
        $invoice = $this->invoice($this->customer()['id'], 10_000);
        $this->as($this->maker);
        $this->act($item, 'propose', ['action' => 'assign', 'business_id' => $other->id, 'invoice_id' => $invoice['id'], 'note' => 'Wrong invoice'])->assertJsonValidationErrors('invoice_id');

        // The provider reference already belongs to a payment: assigning would double-count it.
        $this->act($item, 'propose', ['action' => 'assign', 'business_id' => $this->business->id, 'note' => 'Assign it'])->assertOk();
        $this->signIn($this->owner);
        $intent = $this->requestPayment(['customer_id' => $this->customer()['id'], 'amount' => 25_000])->json('data');
        $this->simulate($intent['id'])->assertOk();
        Payment::sole()->forceFill(['provider' => 'mock', 'provider_reference' => 'MP-evt_stray'])->save();
        $this->as($this->checker);
        $this->act($item, 'approve')->assertUnprocessable();
        $this->assertSame(25_000, $this->held('suspense'));
    }

    public function test_refund_is_approved_then_booked_when_sent(): void
    {
        $this->strayPayment()->assertOk();
        $item = SuspenseItem::sole();

        $this->as($this->maker);
        $this->act($item, 'propose', ['action' => 'refund', 'refund_phone' => '0712 000 111', 'note' => 'Wrong merchant number'])->assertOk();
        $this->as($this->checker);
        $this->act($item, 'approve')->assertOk()->assertJsonPath('data.status', 'refund_approved')->assertJsonPath('can.refunded', true);
        $this->assertSame(25_000, $this->held('suspense')); // still held until it is sent

        $this->act($item, 'refunded', ['reference' => 'MPESA-RF-991'])->assertOk()
            ->assertJsonPath('data.resolution', 'refunded')->assertJsonPath('data.resolution_reference', 'MPESA-RF-991');
        $this->assertSame(0, $this->held('suspense'));
        $this->assertLedgerBalanced();
    }

    public function test_write_off_moves_the_money_to_income(): void
    {
        $this->strayPayment(7_000)->assertOk();
        $item = SuspenseItem::sole();

        $this->as($this->maker);
        $this->act($item, 'propose', ['action' => 'write_off', 'note' => 'No payer found after 90 days'])->assertOk();
        $this->as($this->checker);
        $this->act($item, 'reject', ['note' => 'Try the payer once more'])->assertOk()->assertJsonPath('data.status', 'open');
        $this->as($this->maker);
        $this->act($item, 'propose', ['action' => 'write_off', 'note' => 'Tried again, no answer'])->assertOk();
        $this->as($this->checker);
        $this->act($item, 'approve')->assertOk()->assertJsonPath('data.resolution', 'written_off');

        $this->assertSame(0, $this->held('suspense'));
        $this->assertSame(7_000, $this->held('suspense_income'));
        $this->assertLedgerBalanced();
        $this->assertTrue(AuditLog::where('action', 'suspense.rejected')->exists());
    }

    public function test_dismiss_only_when_no_money_is_held(): void
    {
        $this->strayPayment()->assertOk();
        $money = SuspenseItem::sole();
        $event = app(SuspenseDesk::class)->capture('payout_unmatched', 'snippe', 'Payout callback for a payout NguzoPay cannot find.', ['provider_reference' => 'snp-po-x']);

        $this->as($this->maker);
        $this->act($money, 'dismiss', ['note' => 'Nothing to do'])->assertJsonValidationErrors('item');
        $this->act($event, 'propose', ['action' => 'refund', 'note' => 'Refund it'])->assertJsonValidationErrors('action');
        $this->act($event, 'dismiss', ['note' => 'Test payout from the Snippe dashboard'])->assertOk()->assertJsonPath('data.resolution', 'dismissed');

        // Withdraw is for the proposer only.
        $this->act($money, 'propose', ['action' => 'refund', 'refund_phone' => '255712000111', 'note' => 'Refund it'])->assertOk();
        $this->as($this->checker);
        $this->act($money, 'withdraw')->assertUnprocessable();
        $this->as($this->maker);
        $this->act($money, 'withdraw')->assertOk()->assertJsonPath('data.status', 'open');
    }

    public function test_list_filters_summary_export_and_events(): void
    {
        $this->strayPayment(25_000, 'evtA')->assertOk();
        $this->strayPayment(10_000, 'evtB')->assertOk();
        app(SuspenseDesk::class)->capture('payout_unmatched', 'snippe', 'Payout callback', ['provider_reference' => 'snp-po-x']);

        $this->as($this->maker);
        $res = $this->getJson('/api/v1/admin/suspense?stage=open')->assertOk();
        $this->assertSame(3, $res->json('meta.total'));
        $this->assertSame(35_000, collect($res->json('summary'))->firstWhere('key', 'held')['value']);
        $this->assertSame(3, $res->json('counts.open'));
        $this->assertSame(2, $res->json('counts.events'));

        $this->assertSame(2, $this->getJson('/api/v1/admin/suspense?money=held')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/admin/suspense?kind=payout_unmatched')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/v1/admin/suspense?q=evtB')->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/v1/admin/suspense?stage=resolved')->json('meta.total'));

        $print = $this->getJson('/api/v1/admin/reports/suspense/export?format=json&money=held')->assertOk();
        $this->assertCount(2, $print->json('data.rows'));
        $this->assertContains('Money held by NguzoPay', $print->json('data.filters'));

        $events = $this->getJson('/api/v1/admin/suspense/events')->assertOk();
        $this->assertSame(2, $events->json('meta.total'));
        $this->assertCount(1, $events->json('data.0.suspense'));

        $this->getJson('/api/v1/admin/suspense/lookup?q='.$this->business->code)->assertOk()->assertJsonPath('data.0.id', $this->business->id);
    }

    public function test_creating_by_hand_from_an_old_event(): void
    {
        // An unmatched event from before the desk existed.
        $event = InboundEvent::create(['provider' => 'mock', 'event_key' => 'old', 'event_type' => 'payment.succeeded', 'signature_ok' => true, 'payload' => ['amount' => 9_000], 'status' => 'unmatched']);

        $this->as($this->maker);
        $this->postJson('/api/v1/admin/suspense', ['kind' => 'unmatched_payment', 'provider' => 'mock', 'summary' => 'Old payment', 'confirm_password' => 'password123'])
            ->assertJsonValidationErrors('kind');
        $this->postJson('/api/v1/admin/suspense', ['inbound_event_id' => $event->id, 'kind' => 'unmatched_payment', 'amount' => 9_000, 'summary' => 'Old payment found in the provider statement', 'confirm_password' => 'password123'])
            ->assertCreated()->assertJsonPath('data.holds_money', true)->assertJsonPath('history.0.by', 'Maker Admin');
        $this->assertSame(9_000, $this->held('suspense'));
        $this->assertLedgerBalanced();
    }

    public function test_only_platform_admins_with_their_password(): void
    {
        $this->strayPayment()->assertOk();
        $item = SuspenseItem::sole();

        $this->signIn($this->owner);
        $this->getJson('/api/v1/admin/suspense')->assertForbidden();
        $this->postJson("/api/v1/admin/suspense/{$item->id}/propose", ['action' => 'refund', 'refund_phone' => '255712000111', 'note' => 'Refund it', 'confirm_password' => 'password123'])->assertForbidden();

        $this->as($this->maker);
        $this->postJson("/api/v1/admin/suspense/{$item->id}/propose", ['action' => 'refund', 'refund_phone' => '255712000111', 'note' => 'Refund it'])->assertUnprocessable();
        $this->assertSame('open', $item->fresh()->status);
    }

    public function test_old_items_are_emailed_to_admins(): void
    {
        Notification::fake();
        $this->strayPayment()->assertOk();
        $this->artisan('nguzopay:suspense:remind')->expectsOutputToContain('No old suspense items')->assertSuccessful();

        $this->travel(3)->days();
        $this->artisan('nguzopay:suspense:remind')->assertSuccessful();
        Notification::assertSentTo([$this->maker, $this->checker], SuspenseAgeing::class, fn (SuspenseAgeing $n) => $n->heldAmount === 25_000 && count($n->items) === 1);
        Notification::assertNotSentTo($this->owner, SuspenseAgeing::class);
    }
}
