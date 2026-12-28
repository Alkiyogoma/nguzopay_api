<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\ControlNumber;
use App\Domain\Billing\Models\Customer;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Control numbers carry the NguzoPay brand on every bank receipt: "NG" prefix
 * + 4-digit merchant code + 5-digit sequence + Luhn check digit = 12 chars,
 * e.g. NG 1001 00045 7 → "NG10010004570". The check digit catches a mistyped
 * character before the bank asks us (D-018). Non-alphanumerics and case are
 * ignored when a bank hands back the reference ("ng-1001 00045-7" resolves).
 */
class ControlNumberService
{
    public function forInvoice(Invoice $invoice): ControlNumber
    {
        return ControlNumber::where('invoice_id', $invoice->id)->first()
            ?? $this->issue($invoice->business_id, ['type' => 'invoice', 'invoice_id' => $invoice->id, 'customer_id' => $invoice->customer_id]);
    }

    /** The customer's permanent account number: always resolves to the outstanding balance. */
    public function forCustomer(Customer $customer): ControlNumber
    {
        return ControlNumber::where('customer_id', $customer->id)->where('type', 'customer')->first()
            ?? $this->issue($customer->business_id, ['type' => 'customer', 'customer_id' => $customer->id]);
    }

    public function find(string $number): ?ControlNumber
    {
        $number = self::normalize($number);

        return self::isValid($number) ? ControlNumber::where('number', $number)->first() : null;
    }

    /** Strip anything that isn't a letter or digit and upper-case, so "ng 1001 00045-7" matches "NG10010004570". */
    public static function normalize(string $number): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $number));
    }

    public static function isValid(string $number): bool
    {
        return (bool) preg_match('/^NG\d{10}$/', $number) && self::luhn(substr($number, 2, -1)) === (int) substr($number, -1);
    }

    public static function luhn(string $digits): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($digits)) as $i => $d) {
            $d = (int) $d * ($i % 2 === 0 ? 2 : 1);
            $sum += $d > 9 ? $d - 9 : $d;
        }

        return (10 - $sum % 10) % 10;
    }

    private function issue(string $businessId, array $attributes): ControlNumber
    {
        return DB::transaction(function () use ($businessId, $attributes) {
            $business = Business::whereKey($businessId)->lockForUpdate()->firstOrFail();
            $sequence = $business->next_control_sequence;
            Business::whereKey($businessId)->increment('next_control_sequence');

            $base = str_pad((string) $business->code, 4, '0', STR_PAD_LEFT).str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);

            return ControlNumber::create($attributes + [
                'business_id' => $businessId,
                'number' => 'NG'.$base.self::luhn($base),
            ]);
        });
    }
}
