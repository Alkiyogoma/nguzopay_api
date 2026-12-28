<?php

namespace App\Domain\Collections\Billers;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\ControlNumber;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\ControlNumberService;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\Payment;
use App\Domain\Collections\Services\PaymentRecorder;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Azampay Bill Pay (Azampay schema, tag "Bill Pay API"): Azampay calls NguzoPay so
 * payers on Azampay channels can pay NguzoPay control numbers and account numbers.
 * BillIdentifier = our control number; MerchantReferenceId = our receipt number.
 *
 * The schema defines only StatusCode 0 = success. The other codes below are ours and
 * must be agreed with Azampay before go-live (DEVELOPMENT_PLAN §4 Azampay, item 8).
 * As with NMB, an exact replay of a payment we already recorded answers success with
 * the original receipt, so money we booked is never reported as failed.
 */
class AzampayBiller
{
    public const BILLER = 'azampay';

    public const PROVIDER = 'azampay_billpay';

    public const SUCCESS = 0;

    public const NOT_FOUND = 1;

    public const EXPIRED = 2;

    public const ALREADY_PAID = 3;

    public const INVALID_AMOUNT = 4;

    public const DUPLICATE = 5;

    public const UNAUTHORIZED = 6;

    public const BAD_REQUEST = 7;

    public const ERROR = 9;

    public function __construct(private readonly BillLookup $lookup, private readonly PaymentRecorder $recorder) {}

    public function nameLookup(array $data): array
    {
        $reference = $this->reference($data['BillIdentifier'] ?? null);
        if ($reference === '') {
            return self::failure(self::BAD_REQUEST, 'BillIdentifier is required.');
        }
        if (! $this->currencyOk($data)) {
            return self::failure(self::BAD_REQUEST, 'Only TZS is accepted.', ['BillIdentifier' => $reference]);
        }

        [$control, $reason] = $this->lookup->resolve($reference);
        if (! $control) {
            return $reason === 'expired'
                ? self::failure(self::EXPIRED, 'The bill has expired.', ['BillIdentifier' => $reference])
                : self::failure(self::NOT_FOUND, 'No bill was found for the provided BillIdentifier.', ['BillIdentifier' => $reference]);
        }

        $amount = $this->lookup->outstanding($control);
        if ($control->invoice && $amount === 0) {
            return self::failure(self::ALREADY_PAID, 'The bill is already paid.', ['BillIdentifier' => $control->number]);
        }

        return [
            'Name' => $control->customer->name,
            'BillAmount' => $amount,
            'BillIdentifier' => $control->number,
            'Status' => 'Success',
            'Message' => 'Name found for the provided BillIdentifier.',
            'StatusCode' => self::SUCCESS,
        ];
    }

    public function payment(array $data, array $raw): array
    {
        $pgReference = trim((string) ($data['PgReferenceId'] ?? ''));
        $fspReference = trim((string) ($data['FspReferenceId'] ?? ''));
        $reference = $this->reference($data['BillIdentifier'] ?? null);
        $amountValue = $data['Amount'] ?? null;
        $amount = is_numeric($amountValue) ? (int) round((float) $amountValue) : 0;

        if ($pgReference === '' || $reference === '') {
            return self::failure(self::BAD_REQUEST, 'PgReferenceId and BillIdentifier are required.');
        }
        if ($amount <= 0 || (float) $amountValue != $amount) {
            return self::failure(self::INVALID_AMOUNT, 'Amount must be a whole number of TZS above zero.');
        }
        if (! $this->currencyOk($data)) {
            return self::failure(self::BAD_REQUEST, 'Only TZS is accepted.');
        }

        if ($replay = $this->replay($pgReference, $fspReference, $reference, $amount)) {
            return $replay;
        }

        [$control, $reason] = $this->lookup->resolve($reference);
        if (! $control) {
            return $reason === 'expired'
                ? self::failure(self::EXPIRED, 'The bill has expired.')
                : self::failure(self::NOT_FOUND, 'No bill was found for the provided BillIdentifier.');
        }

        try {
            $outcome = DB::transaction(function () use ($control, $data, $raw, $pgReference, $fspReference, $amount) {
                // Read under the lock, so two payments for one fixed bill cannot both pass.
                $invoice = $control->invoice ? Invoice::whereKey($control->invoice->id)->lockForUpdate()->first() : null;
                if ($refusal = $this->amountRefusal($control, $invoice, $amount)) {
                    return $refusal;
                }

                $payment = $this->recorder->record($control->business, $control->customer, [
                    'provider' => self::PROVIDER,
                    'provider_reference' => $pgReference,
                    'control_number_id' => $control->id,
                    'channel' => 'mobile_money',
                    'amount' => $amount,
                    'paid_at' => $this->timestamp($data['TimeStamp'] ?? null),
                    'details' => array_filter([
                        'source' => 'Azampay Bill Pay',
                        'fsp_reference' => $fspReference ?: null,
                        'fsp_code' => $this->text($data['FspCode'] ?? null, 50),
                        'description' => $this->text($data['PaymentDesc'] ?? null, 190),
                        'bill_type' => $this->text($data['BillType'] ?? null, 50),
                        'timestamp' => $this->text($data['TimeStamp'] ?? null, 40),
                    ]),
                ], null, $invoice, oldestFirst: $invoice === null);

                InboundEvent::create([
                    'provider' => self::PROVIDER,
                    'event_key' => $pgReference,
                    'event_type' => 'bill.payment',
                    'signature_ok' => true,
                    'payload' => $raw,
                    'status' => 'processed',
                    'processed_at' => now(),
                ]);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            // The same payment arrived twice at the same moment.
            return $this->replay($pgReference, $fspReference, $reference, $amount)
                ?? self::failure(self::DUPLICATE, 'Duplicate PgReferenceId or FspReferenceId.');
        } catch (Throwable $e) {
            report($e);

            return self::failure(self::ERROR, 'The payment could not be processed.');
        }

        return $outcome instanceof Payment ? $this->receipt($outcome) : $outcome;
    }

    public function statusCheck(array $body): array
    {
        $reference = trim((string) ($body['MerchantReferenceId'] ?? ''));
        if ($reference === '') {
            return self::failure(self::BAD_REQUEST, 'MerchantReferenceId is required.');
        }

        $payment = Payment::where('provider', self::PROVIDER)->where('receipt_number', $reference)->first();
        if (! $payment) {
            return self::failure(self::NOT_FOUND, 'No payment was found for the provided MerchantReferenceId.', ['MerchantReferenceId' => $reference]);
        }

        if ($payment->status !== 'succeeded') {
            return [
                'MerchantReferenceId' => $payment->receipt_number,
                'Status' => ucfirst((string) $payment->status),
                'StatusCode' => self::ERROR,
                'Message' => 'The payment was '.$payment->status.'.',
            ];
        }

        return $this->receipt($payment);
    }

    /** Same answer shape Azampay reads on every endpoint. */
    public static function failure(int $code, string $message, array $extra = []): array
    {
        return $extra + ['Status' => 'Failure', 'StatusCode' => $code, 'Message' => $message];
    }

    /**
     * Fixed invoices must be paid in full once; partial invoices and account numbers
     * take at least the merchant's minimum (or the remaining balance, if smaller).
     * Paying more than is owed is allowed: the rest is customer credit (plan §2.4).
     */
    private function amountRefusal(ControlNumber $control, ?Invoice $invoice, int $amount): ?array
    {
        $floor = max(1, (int) config('nguzopay.payments.azampay_billpay.min_amount'));

        if ($invoice) {
            $balance = $invoice->balance();
            if ($invoice->status === InvoiceStatus::Paid || $balance <= 0) {
                return self::failure(self::ALREADY_PAID, 'The bill is already paid.');
            }
            if (! $invoice->allow_partial && $amount < $balance) {
                return self::failure(self::INVALID_AMOUNT, 'This bill must be paid in full ('.$balance.' TZS).');
            }
            $minimum = min($balance, max($floor, $invoice->minimumPayment()));
            if ($amount < $minimum) {
                return self::failure(self::INVALID_AMOUNT, 'The minimum payment is '.$minimum.' TZS.');
            }

            return null;
        }

        $owed = $this->lookup->outstanding($control);
        $minimum = $owed > 0 ? min($owed, $floor) : $floor;

        return $amount < $minimum ? self::failure(self::INVALID_AMOUNT, 'The minimum payment is '.$minimum.' TZS.') : null;
    }

    /**
     * A payment we already recorded. Same details: success with the original receipt.
     * Same PgReferenceId or FspReferenceId with different details: refused.
     */
    private function replay(string $pgReference, string $fspReference, string $reference, int $amount): ?array
    {
        $existing = Payment::where('provider', self::PROVIDER)
            ->where(function ($q) use ($pgReference, $fspReference) {
                $q->where('provider_reference', $pgReference);
                if ($fspReference !== '') {
                    $q->orWhere('details->fsp_reference', $fspReference);
                }
            })
            ->with('controlNumber')->first();

        if (! $existing) {
            return null;
        }

        $same = $existing->provider_reference === $pgReference
            && ($existing->details['fsp_reference'] ?? '') === $fspReference
            && $existing->amount === $amount
            && $existing->controlNumber?->number === $reference;

        return $same ? $this->receipt($existing) : self::failure(self::DUPLICATE, 'Duplicate PgReferenceId or FspReferenceId.');
    }

    private function receipt(Payment $payment): array
    {
        return [
            'MerchantReferenceId' => $payment->receipt_number,
            'Status' => 'Success',
            'StatusCode' => self::SUCCESS,
            'Message' => 'Payment successful.',
        ];
    }

    private function reference(mixed $value): string
    {
        return ControlNumberService::normalize((string) $value);
    }

    private function currencyOk(array $data): bool
    {
        return ! isset($data['Currency']) || strtoupper(trim((string) $data['Currency'])) === 'TZS';
    }

    /** Azampay's timestamp, if sane (not in the future, not older than 30 days); otherwise now. */
    private function timestamp(mixed $value): CarbonInterface
    {
        try {
            $date = is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
        } catch (Throwable) {
            $date = null;
        }

        return $date && $date->lte(now()->addMinutes(5)) && $date->gte(now()->subDays(30)) ? $date->utc() : now();
    }

    private function text(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }
}
