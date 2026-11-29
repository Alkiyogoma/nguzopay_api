<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;

/**
 * A provider that can debit the payer's bank account with a one-time code the
 * payer generated (Azampay bank checkout). The call is made during the payer's
 * request, never from a queue, and is never replayed: the code works once.
 */
interface BankCheckoutProvider
{
    /** False until the provider has enabled bank checkout for NguzoPay. */
    public function bankCheckoutEnabled(): bool;

    public function initiateBankCheckout(PaymentAttempt $attempt, PaymentIntent $intent, BankCheckout $checkout): InitiationResult;
}
