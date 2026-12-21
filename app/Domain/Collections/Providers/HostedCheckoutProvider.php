<?php

namespace App\Domain\Collections\Providers;

/**
 * A provider that hands off the payer to its own hosted checkout page (D-050,
 * GoFreshPay card). The initiate call returns a URL and a provider reference;
 * the payer taps card details on the provider's page, 3DS is handled there,
 * and the real result arrives through the signed webhook.
 */
interface HostedCheckoutProvider
{
    /** False until the provider's card surface has been switched on for this account. */
    public function hostedCheckoutEnabled(): bool;

    /** The URL the provider will redirect the payer BACK to; the ingestor builds it. */
    public function returnUrl(string $attemptId): string;
}
