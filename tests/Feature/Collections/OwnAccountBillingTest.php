<?php

namespace Tests\Feature\Collections;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Notifications\FeeStatementIssued;
use App\Domain\Billing\Pricing\RateCard;
use App\Domain\Business\Enums\StaffRole;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Services\PaymentRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\LedgerAccount;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Notifications\Jobs\SendSms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/** The monthly bill for own-account fees (D-045): sent, due by the 3rd, paid online or recorded by hand. */
class OwnAccountBillingTest extends CollectionsTestCase
{
    private Business $house;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 10:00', 'Africa/Dar_es_Salaam'));
        RateCard::create(['account' => 'own', 'fee_bps' => 50, 'fee_fixed' => 0]); // 0.5%
        $this->house = $this->businessWith(User::factory()->create(), StaffRole::Owner, ['status' => 'active', 'phone' => '255700000777']);
        config(['nguzopay.billing.house_business' => $this->house->code, 'nguzopay.billing.pay_to' => 'CRDB 0150000000, NGUZO Innovations']);
        $this->business->forceFill(['phone' => '255700000123', 'email' => 'accounts@shule.test'])->save();

        // November: one TZS 200,000 payment to the business's own account (fee 1,000).
        $customer = Customer::findOrFail($this->customer()['id']);
        DB::transaction(fn () => app(PaymentRecorder::class)->record($this->business, $customer, [
            'provider' => 'snippe', 'own_account' => true, 'channel' => 'mobile_money', 'provider_reference' => 'own-1', 'amount' => 200_000,
        ], 0));
    }

    private function issue(): FeeStatement
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00', 'Africa/Dar_es_Salaam'));
        $this->artisan('nguzopay:fees:statements')->assertOk();

        return FeeStatement::sole();
    }

    private function receivable(): int
    {
        return app(Ledger::class)->balance(LedgerAccount::where('key', "fee_receivable:{$this->business->id}")->sole());
    }

    public function test_the_bill_is_sent_due_by_the_3rd_and_payable_online(): void
    {
        Notification::fake();
        Bus::fake([SendSms::class]);

        $statement = $this->issue();
        $this->assertSame([1000, 'open', '2026-12-03'], [$statement->total, $statement->status, $statement->due_date->toDateString()]);

        // An invoice from NGUZO's business: the business pays it like any payer.
        $invoice = Invoice::findOrFail($statement->invoice_id);
        $this->assertSame([$this->house->id, 1000, false], [$invoice->business_id, $invoice->amount_due, $invoice->allow_partial]);
        $this->assertSame($this->business->code, $invoice->customer->reference);

        Notification::assertSentTo($this->owner, FeeStatementIssued::class, fn ($n) => ! $n->reminder);
        Notification::assertSentOnDemand(FeeStatementIssued::class, fn ($n, $channels, $notifiable) => $notifiable->routes['mail'] === 'accounts@shule.test');
        Bus::assertDispatched(SendSms::class, fn (SendSms $j) => $j->to === ['255700000123'] && str_contains($j->message, 'TZS 1,000 due by 3 Dec') && str_contains($j->message, $invoice->publicUrl()));
        $mail = (new FeeStatementIssued($statement->id))->toMail($this->owner);
        $this->assertSame($invoice->publicUrl(), $mail->actionUrl);
        $this->assertContains('Or pay by transfer to: CRDB 0150000000, NGUZO Innovations', $mail->introLines);

        $this->getJson($this->url('fee-statements'))->assertJsonPath('data.0.pay_url', $invoice->publicUrl())->assertJsonPath('data.0.overdue', false);

        // Paid online (mobile money through NguzoPay's account): the bill closes itself.
        $payer = $invoice->customer;
        DB::transaction(fn () => app(PaymentRecorder::class)->record($this->house, $payer, [
            'provider' => 'mock', 'channel' => 'mobile_money', 'provider_reference' => 'bill-1', 'amount' => 1000,
        ], 0, $invoice));

        $statement->refresh();
        $this->assertSame('paid', $statement->status);
        $this->assertStringStartsWith('Online:', $statement->reference);
        $this->assertSame(0, $this->receivable());
        $this->assertSame(0, app(Ledger::class)->balance(app(Ledger::class)->merchantPayable($this->house))); // NGUZO doesn't owe itself
        $this->assertSame(0, (int) Payment::where('provider_reference', 'bill-1')->value('platform_fee'));    // no NguzoPay fee on its own bill
        $this->assertLedgerBalanced();
    }

    public function test_finance_records_a_transfer_and_the_invoice_is_voided(): void
    {
        $statement = $this->issue();
        $this->signIn(User::factory()->admin()->withTwoFactor()->create());

        $this->postJson("/api/v1/admin/fee-statements/{$statement->id}/settle", ['action' => 'paid', 'note' => 'CRDB TRF 4471', 'confirm_password' => 'password123'])
            ->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.pay_url', null);

        $this->assertSame(InvoiceStatus::Void, Invoice::findOrFail($statement->invoice_id)->status);
        $this->assertSame(0, $this->receivable());
        $this->assertLedgerBalanced();
    }

    public function test_reminder_on_the_due_date_then_overdue(): void
    {
        Notification::fake();
        $statement = $this->issue();

        $this->travelTo(CarbonImmutable::parse('2026-12-02 08:00', 'Africa/Dar_es_Salaam'));
        $this->artisan('nguzopay:fees:remind')->expectsOutput('0 bill reminder(s) sent.');

        $this->travelTo(CarbonImmutable::parse('2026-12-03 08:00', 'Africa/Dar_es_Salaam'));
        $this->artisan('nguzopay:fees:remind')->expectsOutput('1 bill reminder(s) sent.');
        Notification::assertSentTo($this->owner, FeeStatementIssued::class, fn ($n) => $n->reminder);
        $this->artisan('nguzopay:fees:remind')->expectsOutput('0 bill reminder(s) sent.'); // once only

        $this->assertFalse($statement->refresh()->toPortal()['overdue']);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 09:00', 'Africa/Dar_es_Salaam'));
        $this->assertTrue($statement->refresh()->toPortal()['overdue']);
    }
}
