<?php

namespace App\Domain\Payouts\Rails;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Payouts\Models\Payout;

/**
 * A provider that sends payouts for NguzoPay (Azampay D-033, Snippe D-042).
 * The outcome is only ever accepted from the rail's status endpoint.
 */
interface DisbursementRail
{
    /** Stored in payouts.rail. */
    public function code(): string;

    public function label(): string;

    /** A copy acting for this account: NguzoPay's (null) or a business's own keys (D-043). */
    public function forConnection(?ProviderConnection $connection): static;

    /** Null when this rail can send the payout; otherwise why not. */
    public function cannotSend(Payout $payout): ?string;

    public function disburse(Payout $payout): DisbursementResult;

    /**
     * How a sent payout ended. outcome: success | failure | reversed | null (pending or unknown).
     * provider_reference: the rail's id when it was only learnt now; fee: what the rail charged NguzoPay.
     *
     * @return array{outcome: ?string, reference: ?string, message: ?string, provider_reference?: ?string, fee?: ?int}
     */
    public function status(Payout $payout): array;
}
