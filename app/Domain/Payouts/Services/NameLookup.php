<?php

namespace App\Domain\Payouts\Services;

use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Payouts\Rails\AzampayDisbursement;
use App\Domain\Payouts\Support\TanzanianBanks;

/**
 * Asks a provider whose name an account is registered to, and compares it with the
 * name the business typed (D-050). Azampay answers for Airtel, Mixx and AzamPesa wallets,
 * and for bank accounts once AZAMPAY_LOOKUP_BANKS is on (its schema takes a bank name too).
 * Snippe has no lookup. Everything else is "unavailable" and the business confirms by hand.
 */
class NameLookup
{
    public function __construct(private readonly AzampayDisbursement $azampay) {}

    /**
     * @return array{status: string, name: ?string, message: ?string}
     *                                                                status: matched | mismatch | not_found | unavailable
     */
    public function check(string $channel, ?MobileOperator $operator, ?string $bankCode, string $account, string $expected): array
    {
        if ($this->stubbed()) {
            return $this->stub($account, $expected);
        }

        $bank = match (true) {
            $channel === 'mobile_money' && $operator !== null => AzampayDisbursement::BANKS[$operator->value] ?? null,
            $channel === 'bank' && $bankCode && config('nguzopay.payments.azampay.disbursement.lookup_banks') => TanzanianBanks::ALL[$bankCode] ?? null,
            default => null,
        };
        if (! $bank || ! $this->azampay->lookupReady()) {
            return ['status' => 'unavailable', 'name' => null, 'message' => $channel === 'bank'
                ? 'Bank names can\'t be checked yet. Confirm with the recipient.'
                : 'This network can\'t be checked yet. Confirm with the recipient.'];
        }

        $found = $this->azampay->nameLookup($bank, $account);
        if (! $found['ok'] || ! $found['name']) {
            return ['status' => 'not_found', 'name' => null, 'message' => $found['message'] ?: 'No account found.'];
        }

        return ['status' => self::same($found['name'], $expected) ? 'matched' : 'mismatch', 'name' => $found['name'], 'message' => null];
    }

    /**
     * Names match when every word of the shorter one is in the longer one, or two words
     * are shared ("ASHA MUSSA" vs "Asha J. Mussa"; "Juma Ali Hassan" vs "Juma Hassan").
     */
    public static function same(string $a, string $b): bool
    {
        $words = fn (string $s) => array_values(array_unique(array_filter(
            preg_split('/\s+/', strtolower(preg_replace('/[^a-z\s]/i', ' ', $s))) ?: [],
            fn ($w) => strlen($w) > 1,
        )));
        [$x, $y] = [$words($a), $words($b)];
        if (! $x || ! $y) {
            return false;
        }
        $shared = count(array_intersect($x, $y));

        return $shared === min(count($x), count($y)) || $shared >= 2;
    }

    private function stubbed(): bool
    {
        return config('nguzopay.payouts.name_lookup_stub') && ! app()->environment('production');
    }

    /** Local and test answers: …0000 is not found, …9999 belongs to someone else, the rest match. */
    private function stub(string $account, string $expected): array
    {
        return match (true) {
            str_ends_with($account, '0000') => ['status' => 'not_found', 'name' => null, 'message' => 'No account found (test).'],
            str_ends_with($account, '9999') => ['status' => 'mismatch', 'name' => 'JOHN DOE', 'message' => null],
            default => ['status' => 'matched', 'name' => strtoupper(trim($expected)), 'message' => null],
        };
    }
}
