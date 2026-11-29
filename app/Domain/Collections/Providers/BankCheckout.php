<?php

namespace App\Domain\Collections\Providers;

use LogicException;
use SensitiveParameter;

/**
 * What the payer gives for a bank-account debit: bank, account number and the
 * one-time code from their bank's USSD menu. It lives only for one request: it
 * cannot be serialised (so it can never reach a queue, cache or log) and hides
 * the code from dumps.
 */
final class BankCheckout
{
    public const BANKS = ['crdb' => 'CRDB', 'nmb' => 'NMB'];

    public function __construct(
        public readonly string $bank,
        public readonly string $accountNumber,
        #[SensitiveParameter] private readonly string $otp,
    ) {
        if (! isset(self::BANKS[$bank])) {
            throw new LogicException("Unknown bank [{$bank}].");
        }
    }

    public function otp(): string
    {
        return $this->otp;
    }

    public function bankName(): string
    {
        return self::BANKS[$this->bank];
    }

    /** The account number with all but the last four digits hidden. */
    public function maskedAccount(): string
    {
        return str_repeat('•', max(0, strlen($this->accountNumber) - 4)).substr($this->accountNumber, -4);
    }

    public function __serialize(): array
    {
        throw new LogicException('A bank checkout holds a one-time code and must never be serialised.');
    }

    public function __debugInfo(): array
    {
        return ['bank' => $this->bank, 'account' => $this->maskedAccount(), 'otp' => '[hidden]'];
    }
}
