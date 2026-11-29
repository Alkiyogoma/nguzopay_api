<?php

namespace App\Domain\Payouts\Rails;

/**
 * What a payout rail said when we sent a payout:
 *  - sent: accepted, with the rail's reference; the outcome comes by callback or status check
 *  - ambiguous: no clear answer; the money may move, so never pay it again by hand
 *  - duplicate: the rail already has this payout reference; wait for its outcome
 *  - refused: definitely not sent; the payout can be paid another way
 */
final class DisbursementResult
{
    private function __construct(
        public readonly string $state,
        public readonly ?string $reference,
        public readonly string $message,
        public readonly array $response = [],
    ) {}

    public static function sent(string $reference, string $message, array $response = []): self
    {
        return new self('sent', $reference, $message, $response);
    }

    public static function ambiguous(string $message, array $response = []): self
    {
        return new self('ambiguous', null, $message, $response);
    }

    public static function duplicate(string $message, array $response = []): self
    {
        return new self('duplicate', null, $message, $response);
    }

    public static function refused(string $message, array $response = []): self
    {
        return new self('refused', null, $message, $response);
    }

    public function wentOut(): bool
    {
        return $this->state !== 'refused';
    }
}
