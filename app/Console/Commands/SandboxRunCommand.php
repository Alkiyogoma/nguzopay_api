<?php

namespace App\Console\Commands;

use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Services\ControlNumberService;
use App\Domain\Billing\Services\InvoiceService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Models\PaymentIntent;
use App\Domain\Collections\Providers\MockProvider;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Collections\Services\PaymentIntentService;
use App\Domain\Collections\Services\PaymentReconciler;
use App\Domain\Collections\Services\WebhookIngestor;
use App\Domain\Developers\Models\WebhookEvent;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Ledger\Models\LedgerLine;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Throwable;

/**
 * The P1 exit test (DEVELOPMENT_PLAN §6), against a real provider sandbox:
 *   invoice → partial mobile-money payment → provider webhook → balance correct → ledger balanced,
 * plus the merchant's outbound webhook. Prints each check and exits non-zero on any failure.
 */
class SandboxRunCommand extends Command
{
    protected $signature = 'nguzopay:sandbox:run
        {business : Business id or 4-digit merchant code}
        {--provider= : mock, snippe, azampay or selcom (default: PAYMENTS_DEFAULT_PROVIDER)}
        {--phone= : Payer phone that will approve the push (required for real providers)}
        {--operator= : mpesa, airtel, tigo, halopesa or azampesa (default: from the number)}
        {--amount=1000 : Amount to pay now; the invoice is twice this}
        {--timeout=240 : Seconds to wait for the payer and the provider}
        {--live : Allow running in production (moves real money)}';

    protected $description = 'Run the P1 exit test end to end against a payment provider';

    /** @var list<array{0: string, 1: bool, 2: string}> */
    private array $checks = [];

    public function handle(
        InvoiceService $invoices,
        PaymentIntentService $intents,
        ProviderRegistry $providers,
        ControlNumberService $controls,
        PaymentReconciler $reconciler,
        Ledger $ledger,
        AuditLogger $audit,
    ): int {
        $business = Business::where('id', $this->argument('business'))->orWhere('code', $this->argument('business'))->first();
        if (! $business) {
            $this->error('No business with that id or merchant code.');

            return self::FAILURE;
        }

        $provider = $this->option('provider') ?: $providers->default();
        if (! $providers->isEnabled($provider)) {
            $this->error("Provider \"{$provider}\" is not enabled. Add it to PAYMENTS_PROVIDERS and set its credentials.");

            return self::FAILURE;
        }

        if (app()->isProduction() && ! $this->option('live')) {
            $this->error('This is production: a real provider moves real money. Re-run with --live if that is intended.');

            return self::FAILURE;
        }

        $amount = max(100, (int) $this->option('amount'));
        $phone = PhoneNumber::tryNormalize($this->option('phone') ?: ($provider === 'mock' ? '255712345678' : null));
        if (! $phone) {
            $this->error('Give --phone=07XXXXXXXX: the payer approves the push on that phone.');

            return self::FAILURE;
        }

        if (app()->isProduction() && ! $this->confirm("Charge {$amount} TZS to {$phone} through {$provider} for {$business->displayName()}?")) {
            return self::FAILURE;
        }

        $this->info("Business: {$business->displayName()} ({$business->code}) · provider: {$provider} · payer: ".PhoneNumber::mask($phone));

        // 1. Customer and invoice (twice the amount, so the payment is partial).
        $customer = Customer::where('business_id', $business->id)->where('reference', 'SANDBOX-CHECK')->first();
        if (! $customer) {
            $customer = new Customer(['name' => 'Sandbox check', 'reference' => 'SANDBOX-CHECK', 'phone' => $phone]);
            $customer->business_id = $business->id;
            $customer->save();
        }
        $controls->forCustomer($customer);
        $invoice = $invoices->create($business, [
            'customer_id' => $customer->id,
            'description' => 'P1 exit test '.now()->format('Y-m-d H:i'),
            'lines' => [['description' => 'Sandbox check', 'unit_amount' => $amount * 2]],
            'allow_partial' => true,
            'send_sms' => false,
        ]);
        $this->line("Invoice {$invoice->number}: ".number_format($invoice->amount_due).' TZS');

        $payable = $ledger->merchantPayable($business);
        $payableBefore = $ledger->balance($payable);

        // 2. Payment request (mobile-money push).
        $intent = $intents->create($business, [
            'invoice_id' => $invoice->id,
            'amount' => $amount,
            'phone' => $phone,
            'operator' => $this->option('operator') ?: null,
            'provider' => $provider,
            'description' => 'NguzoPay sandbox check',
            'idempotency_key' => 'sandbox-'.now()->format('YmdHis'),
        ]);
        $this->line("Payment request {$intent->id} created for {$provider}.");

        // 3. Wait for the payer and the provider's webhook (or settle from provider status).
        if ($provider === 'mock') {
            $this->simulateMock($intent);
        }
        // Webhooks are processed on the "payments" queue; real providers may not reach a laptop,
        // so the reconciler also asks the provider directly every 30 s.
        $deadline = time() + (int) $this->option('timeout');
        $lastReconcile = time();
        $reportedPush = $provider === 'mock';
        while (time() < $deadline) {
            $intent->refresh();
            if (! $intent->status->isOpen()) {
                break;
            }
            if (! $reportedPush && $intent->status === IntentStatus::Processing) {
                $attempt = $intent->attempts()->reorder('id', 'desc')->first();
                if ($attempt?->status === IntentStatus::Processing) {
                    $this->warn($attempt->error_kind === 'ambiguous'
                        ? 'The provider did not confirm the push. Approve it if it appears on the phone.'
                        : 'Approve the prompt on the phone now…');
                    $reportedPush = true;
                }
            }
            if ($provider !== 'mock' && time() - $lastReconcile >= 30) {
                $reconciler->run();
                $lastReconcile = time();
                if ($intent->attempts()->where('status', 'pending')->exists()) {
                    $this->warn('The push has not been sent yet. Is a worker running on the "payments" queue?');
                }
            }
            sleep(2);
        }

        $intent->refresh();
        $invoice->refresh();
        $payment = Payment::where('payment_intent_id', $intent->id)->first();

        // 4. Checks.
        $this->check('Payment request succeeded', $intent->status === IntentStatus::Succeeded, $intent->status->value.($intent->failure_reason ? " ({$intent->failure_reason})" : ''));
        $this->check('Payment recorded', (bool) $payment, $payment ? "receipt {$payment->receipt_number}, provider ref {$payment->provider_reference}" : 'none');
        $this->check('Invoice partly paid with the right balance',
            $invoice->amount_paid === $amount && $invoice->balance() === $amount && $invoice->status->value === 'partially_paid',
            "paid {$invoice->amount_paid}, balance {$invoice->balance()}, status {$invoice->status->value}");

        $debits = (int) LedgerLine::sum('debit');
        $credits = (int) LedgerLine::sum('credit');
        $this->check('Ledger balanced (all entries)', $debits === $credits, "debits {$debits}, credits {$credits}");
        if ($payment) {
            $moved = abs($ledger->balance($payable) - $payableBefore);
            $this->check('Merchant balance up by the net amount', $moved === $payment->net_amount,
                "net {$payment->net_amount} (amount {$payment->amount} − provider fee {$payment->provider_fee} − NguzoPay fee {$payment->platform_fee}), ledger moved {$moved}");

            $event = $this->waitForEvent($business, $payment);
            if ($event) {
                $statuses = $event->deliveries->map(fn ($d) => $d->status.($d->last_status_code ? " HTTP {$d->last_status_code}" : '').($d->last_error ? " {$d->last_error}" : ''))->implode('; ');
                $this->check('Merchant webhook payment.succeeded delivered', $event->deliveries->every(fn ($d) => $d->status === 'succeeded'), $statuses);
            } else {
                $this->line('  · No webhook endpoint for payment.succeeded on this business: outbound webhook not tested.');
            }
        }

        $this->table(['Check', 'Result', 'Detail'], array_map(fn ($c) => [$c[0], $c[1] ? 'PASS' : 'FAIL', $c[2]], $this->checks));
        $passed = collect($this->checks)->every(fn ($c) => $c[1]);

        $audit->record('sandbox.run', $intent, [
            'provider' => $provider, 'amount' => $amount, 'passed' => $passed,
            'checks' => array_map(fn ($c) => ['check' => $c[0], 'passed' => $c[1]], $this->checks),
        ], business: $business);

        $passed ? $this->info('P1 exit test passed.') : $this->error('P1 exit test failed.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    private function simulateMock(PaymentIntent $intent): void
    {
        // The push goes out from the "payments" queue; wait for it before the payer "answers".
        $deadline = time() + 30;
        do {
            $attempt = $intent->attempts()->reorder('id', 'desc')->first();
            if ($attempt && $attempt->status !== IntentStatus::Pending) {
                break;
            }
            sleep(1);
        } while (time() < $deadline);

        if (! $attempt || $attempt->status === IntentStatus::Pending) {
            $this->warn('The push was not sent within 30 s. Is a worker running on the "payments" queue?');

            return;
        }
        $webhook = app(MockProvider::class)->simulate($attempt->load('intent'), 'success');
        app(WebhookIngestor::class)->ingest('mock', Request::create('/api/v1/webhooks/mock', 'POST', server: [
            'HTTP_X_MOCK_SIGNATURE' => $webhook['signature'],
            'CONTENT_TYPE' => 'application/json',
        ], content: $webhook['body']));
    }

    /** The payment.succeeded event for this payment, once its deliveries have had a try. */
    private function waitForEvent(Business $business, Payment $payment): ?WebhookEvent
    {
        $deadline = time() + 30;
        do {
            $event = WebhookEvent::where('business_id', $business->id)->where('type', 'payment.succeeded')
                ->where('payload->id', $payment->id)->with('deliveries')->latest()->first();
            if (! $event || $event->deliveries->every(fn ($d) => $d->status !== 'pending' || $d->attempts > 0)) {
                return $event;
            }
            try {
                sleep(2);
            } catch (Throwable) {
                return $event;
            }
        } while (time() < $deadline);

        return $event;
    }

    private function check(string $name, bool $ok, string $detail): void
    {
        $this->checks[] = [$name, $ok, $detail];
    }
}
