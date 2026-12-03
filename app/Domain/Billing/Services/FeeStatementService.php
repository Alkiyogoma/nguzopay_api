<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Notifications\FeeStatementIssued;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\Payment;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Notifications\Jobs\SendSms;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Platform\Services\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Monthly statements of NguzoPay's fees on businesses' own provider accounts (D-043).
 * Those payments and payouts never pass through NguzoPay, so the fee is owed (ledger:
 * fee_receivable:{business}) and collected once a month.
 */
class FeeStatementService
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly AuditLogger $audit,
        private readonly InvoiceService $invoices,
    ) {}

    /** NGUZO's own business on the platform: bills are its invoices (D-045). Null = record payments by hand only. */
    public function houseBusiness(): ?Business
    {
        $code = config('nguzopay.billing.house_business');

        return $code ? Business::where('code', $code)->first() : null;
    }

    /**
     * Issue the bill as an invoice from NGUZO's business, so the business pays it online like any
     * payer (mobile money through NguzoPay's Snippe/Azampay, or the control number).
     */
    public function invoiceFor(FeeStatement $statement): ?Invoice
    {
        $house = $this->houseBusiness();
        if (! $house || $statement->invoice_id || $statement->status !== 'open' || $house->id === $statement->business_id) {
            return $statement->invoice;
        }

        $business = $statement->business()->firstOrFail();
        $customer = Customer::where('business_id', $house->id)->where('reference', $business->code)->first();
        if (! $customer) {
            $customer = new Customer(['reference' => $business->code, 'name' => $business->displayName(), 'phone' => $business->phone, 'email' => $business->email]);
            $customer->business_id = $house->id;
            $customer->save();
        }

        $invoice = $this->invoices->create($house, [
            'customer_id' => $customer->id,
            'external_reference' => $statement->number,
            'description' => 'NguzoPay fees '.$statement->period_start->format('F Y'),
            'due_date' => $statement->due_date->toDateString(),
            'allow_partial' => false,
            'lines' => array_values(array_filter([
                $statement->payment_fees > 0 ? ['description' => "Fees on {$statement->payments_count} payment(s) on your own accounts", 'unit_amount' => $statement->payment_fees] : null,
                $statement->payout_fees > 0 ? ['description' => "Fees on {$statement->payouts_count} payout(s) from your own accounts", 'unit_amount' => $statement->payout_fees] : null,
            ])),
        ]);
        $statement->forceFill(['invoice_id' => $invoice->id])->save();

        return $invoice;
    }

    /**
     * The bill's invoice was paid: close the bill. NGUZO's own business is NguzoPay, so what the
     * ledger says it "owes" that business is cancelled against the receivable; the provider's
     * fee on the payment is a collection cost.
     */
    public function paidByInvoice(Invoice $invoice): void
    {
        DB::transaction(function () use ($invoice) {
            $statement = FeeStatement::where('invoice_id', $invoice->id)->lockForUpdate()->first();
            if (! $statement || $statement->status !== 'open') {
                return;
            }

            $payments = Payment::whereIn('id', $invoice->allocations()->whereNotNull('payment_id')->pluck('payment_id'))->get();
            $net = min($statement->total, (int) $payments->sum('net_amount'));
            $this->ledger->post('fee_statement.paid', $statement, [
                [$this->ledger->merchantPayable($invoice->business_id), $net, 0],
                [$this->ledger->account('collection_costs', AccountType::Expense), $statement->total - $net, 0],
                [$this->ledger->account("fee_receivable:{$statement->business_id}", AccountType::Asset, $statement->business_id), 0, $statement->total],
            ], "Fee statement {$statement->number} paid online");

            $statement->forceFill(['status' => 'paid', 'reference' => mb_substr('Online: '.$payments->pluck('receipt_number')->filter()->implode(', '), 0, 100), 'paid_at' => now()])->save();
            $this->audit->record('fee_statement.paid', $statement, ['number' => $statement->number, 'total' => $statement->total, 'via' => 'invoice'], business: $statement->business);
        });
    }

    /** Close a month (default: last month) for every business with own-account activity. */
    public function close(?CarbonImmutable $month = null): Collection
    {
        $tz = (string) config('nguzopay.settlement.timezone', 'Africa/Dar_es_Salaam');
        $start = ($month ?? CarbonImmutable::now($tz)->subMonthNoOverflow())->startOfMonth();
        $end = $start->endOfMonth();
        [$from, $to] = [$start->utc(), $end->utc()];

        $businessIds = Payment::where('own_account', true)->where('status', 'succeeded')->whereNull('fee_statement_id')->whereBetween('paid_at', [$from, $to])->distinct()->pluck('business_id')
            ->merge(Payout::where('kind', 'direct')->where('status', 'completed')->whereNull('fee_statement_id')->whereBetween('processed_at', [$from, $to])->distinct()->pluck('business_id'))
            ->unique();

        return $businessIds->map(fn (string $id) => DB::transaction(function () use ($id, $start, $end, $from, $to) {
            if (FeeStatement::where('business_id', $id)->whereDate('period_start', $start->toDateString())->exists()) {
                return null;
            }

            $payments = Payment::where('business_id', $id)->where('own_account', true)->where('status', 'succeeded')
                ->whereNull('fee_statement_id')->whereBetween('paid_at', [$from, $to])->lockForUpdate()->get();
            $payouts = Payout::where('business_id', $id)->where('kind', 'direct')->where('status', 'completed')
                ->whereNull('fee_statement_id')->whereBetween('processed_at', [$from, $to])->lockForUpdate()->get();

            $business = Business::findOrFail($id);
            $statement = FeeStatement::create([
                'business_id' => $id,
                'number' => 'FS'.$start->format('Ym').'-'.$business->code,
                'period_start' => $start->toDateString(),
                'period_end' => $end->toDateString(),
                'payments_count' => $payments->count(),
                'payments_amount' => $payments->sum('amount'),
                'payment_fees' => $payments->sum('platform_fee'),
                'payouts_count' => $payouts->count(),
                'payout_fees' => $payouts->sum('fee'),
                'total' => $payments->sum('platform_fee') + $payouts->sum('fee'),
                'status' => $payments->sum('platform_fee') + $payouts->sum('fee') > 0 ? 'open' : 'paid',
                'due_date' => $this->dueDate($end)->toDateString(),
            ]);

            Payment::whereIn('id', $payments->pluck('id'))->update(['fee_statement_id' => $statement->id]);
            Payout::whereIn('id', $payouts->pluck('id'))->update(['fee_statement_id' => $statement->id]);
            $this->audit->record('fee_statement.issued', $statement, ['number' => $statement->number, 'total' => $statement->total], business: $business);

            if ($statement->status === 'open') {
                $this->invoiceFor($statement);
                DB::afterCommit(fn () => $this->send($statement));
            }

            return $statement;
        }))->filter()->values();
    }

    /**
     * Due by the 3rd (NGUZOPAY_BILL_DUE_DAY) of the month after the period. A bill issued late
     * (after that day) still gets two days.
     */
    public function dueDate(CarbonImmutable $periodEnd): CarbonImmutable
    {
        $tz = (string) config('nguzopay.settlement.timezone', 'Africa/Dar_es_Salaam');
        $due = $periodEnd->addDay()->startOfMonth()->setDay(max(1, (int) config('nguzopay.billing.due_day')));
        $earliest = CarbonImmutable::now($tz)->startOfDay()->addDays(2);

        return $due->lt($earliest) ? $earliest : $due;
    }

    /** Email the owner and the business's email, and text the business, the bill (or its reminder). */
    public function send(FeeStatement $statement, bool $reminder = false): void
    {
        $statement->loadMissing('business.owner.user');
        $business = $statement->business;
        $owner = $business->owner?->user;

        $notification = new FeeStatementIssued($statement->id, $reminder);
        $owner?->notify($notification);
        if ($business->email && strcasecmp($business->email, (string) $owner?->email) !== 0) {
            Notification::route('mail', $business->email)->notify($notification);
        }

        $phone = $business->phone ?: $owner?->phone;
        if ($phone) {
            $text = $reminder
                ? "NguzoPay: your bill {$statement->number} of TZS ".number_format($statement->total).' is due today.'
                : 'NguzoPay bill '.$statement->period_start->format('M Y').': TZS '.number_format($statement->total).' due by '.$statement->due_date->format('j M').". Ref {$statement->number}.";
            if ($url = $statement->invoice?->publicUrl()) {
                $text .= " Pay: {$url}";
            }
            SendSms::dispatch((string) config('nguzopay.sms.default_sender_id'), [$phone], $text, 'fee_statement');
        }

        $statement->forceFill($reminder ? ['reminded_at' => now()] : ['sent_at' => now()])->save();
        $this->audit->record($reminder ? 'fee_statement.reminded' : 'fee_statement.sent', $statement, ['number' => $statement->number, 'to' => array_values(array_filter([$owner?->email, $business->email, $phone ? 'sms' : null]))], business: $business);
    }

    /** On the due date, remind businesses whose bill is still open. */
    public function remind(): int
    {
        $tz = (string) config('nguzopay.settlement.timezone', 'Africa/Dar_es_Salaam');
        $due = FeeStatement::where('status', 'open')->whereNull('reminded_at')
            ->whereDate('due_date', '<=', CarbonImmutable::now($tz)->toDateString())->get();

        $due->each(fn (FeeStatement $s) => $this->send($s, reminder: true));

        return $due->count();
    }

    /** NGUZO finance received the money (bank transfer, mobile money) for a statement. */
    public function markPaid(FeeStatement $statement, string $reference, User $admin): FeeStatement
    {
        return $this->settle($statement, 'paid', $admin, $reference);
    }

    /** NGUZO forgives a statement (e.g. pilot). Booked as a cost, never silently. */
    public function waive(FeeStatement $statement, string $reason, User $admin): FeeStatement
    {
        return $this->settle($statement, 'waived', $admin, $reason);
    }

    private function settle(FeeStatement $statement, string $to, User $admin, string $note): FeeStatement
    {
        return DB::transaction(function () use ($statement, $to, $admin, $note) {
            $statement = FeeStatement::whereKey($statement->id)->lockForUpdate()->firstOrFail();
            if ($statement->status !== 'open') {
                throw ValidationException::withMessages(['status' => "This statement is already {$statement->status}."]);
            }

            $receivable = $this->ledger->account("fee_receivable:{$statement->business_id}", AccountType::Asset, $statement->business_id);
            $this->ledger->post("fee_statement.{$to}", $statement, [
                [$to === 'paid' ? $this->ledger->account('fee_collections', AccountType::Asset) : $this->ledger->account('fee_waivers', AccountType::Expense), $statement->total, 0],
                [$receivable, 0, $statement->total],
            ], "Fee statement {$statement->number} {$to}");

            // Settled by hand: the online invoice must not be payable any more.
            $invoice = $statement->invoice;
            if ($invoice && $invoice->status->acceptsPayment() && $invoice->amount_paid === 0) {
                $this->invoices->void($invoice, $to === 'paid' ? "Paid by transfer ({$note})" : "Waived ({$note})", $admin);
            }

            $statement->forceFill(['status' => $to, 'reference' => mb_substr($note, 0, 100), 'paid_at' => now(), 'closed_by' => $admin->id])->save();
            $this->audit->record("fee_statement.{$to}", $statement, ['number' => $statement->number, 'total' => $statement->total, 'note' => $note], actor: $admin, business: $statement->business);

            return $statement;
        });
    }
}
