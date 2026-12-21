<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * GoFreshPay / Moko Afrika — card collection via the hosted Unified Checkout (D-050).
 *
 * Request flow:
 *   1. POST /api/v1/payment/orders with HMAC-signed body → { data: { links, transaction_uuid } }
 *   2. Payer is redirected to `links`, taps card, 3DS at Cybersource
 *   3. Payer returns to our own return URL with query params (informational only)
 *   4. Signed webhook POST on our callback_url carries the SUCCESS/FAILED result
 *
 * Auth differs from the MM surface: HMAC-SHA256(api_secret, body + X-Timestamp),
 * sent in X-API-Key / X-Timestamp / X-Signature headers. Webhook signatures use a
 * separate callback_secret and the Stripe-style header "t=UNIX,v1=HEX".
 *
 * Amounts in `amount` are DECIMAL on this surface (e.g. "1.00"), unlike the MM
 * surface, so we convert `$intent->amount` (minor units) into the major-unit
 * decimal string that Moko expects.
 */
class GoFreshPayCardProvider implements CollectionProvider, HostedCheckoutProvider
{
    use UsesProviderAccount;

    private const WEBHOOK_TOLERANCE = 300;

    public function code(): string
    {
        return 'gofreshpay_card';
    }

    protected function accountConfigKey(): string
    {
        // Both surfaces share one config key (one Moko account per business).
        return 'gofreshpay';
    }

    public function hostedCheckoutEnabled(): bool
    {
        return (bool) $this->cfg('card_api_key') && (bool) $this->cfg('card_api_secret');
    }

    public function returnUrl(string $attemptId): string
    {
        $base = rtrim((string) config('nguzopay.payments.webhook_base_url'), '/');

        return $base.'/api/v1/webhooks/gofreshpay_card/return?attempt='.$attemptId;
    }

    public function checkCredentials(): ?string
    {
        if (! $this->cfg('card_api_key') || ! $this->cfg('card_api_secret') || ! $this->cfg('card_callback_secret')) {
            return 'Enter the card API key, API secret and callback secret.';
        }

        try {
            // Status on a known-missing uuid still authenticates: a 404 proves the keys work.
            [$body, $ts, $sig] = $this->signBody(['transaction_uuid' => 'FP-00000000-000000-00000000-CD']);
            $response = $this->cardHttp()
                ->withHeaders(['X-API-Key' => (string) $this->cfg('card_api_key'), 'X-Timestamp' => $ts, 'X-Signature' => $sig])
                ->withBody($body, 'application/json')
                ->post('/api/v1/payment/status');
        } catch (ConnectionException) {
            return 'GoFreshPay did not answer. Try again.';
        }

        return match (true) {
            $response->status() === 404 => null, // Auth passed, tx just doesn't exist.
            $response->successful() => null,
            $response->status() === 401, $response->status() === 403 => 'GoFreshPay refused these card credentials.',
            default => 'GoFreshPay card API answered '.$response->status().'. Try again.',
        };
    }

    public function limits(): array
    {
        return ['min' => 1, 'max' => PHP_INT_MAX];
    }

    public function requiresOperator(): bool
    {
        return false; // Card flow does not pick an operator.
    }

    public function initiate(PaymentAttempt $attempt, PaymentIntent $intent): InitiationResult
    {
        if (! $this->hostedCheckoutEnabled()) {
            return InitiationResult::failed('GoFreshPay card is not switched on for this account.');
        }
        if (! in_array($intent->currency, ['USD', 'CDF'], true)) {
            return InitiationResult::failed("GoFreshPay card does not accept {$intent->currency}. Allowed: USD, CDF.");
        }

        $min = (array) $this->cfg('card_min_amount');
        if (isset($min[$intent->currency]) && $intent->amount < (int) $min[$intent->currency]) {
            return InitiationResult::failed('Amount below GoFreshPay card minimum for '.$intent->currency.'.');
        }

        [$first, $last] = $intent->customer->nameParts();
        $email = $intent->customer->email ?: ($intent->business->email ?: (string) $this->cfg('fallback_email'));

        $payload = $attempt->request ?: [
            'amount' => number_format($intent->amount / 100, 2, '.', ''),
            'currency' => $intent->currency,
            'merchant_reference' => $attempt->id,
            'callback_url' => $this->callbackUrl('gofreshpay_card'),
            'return_url' => $this->returnUrl($attempt->id),
            'cancel_url' => $this->returnUrl($attempt->id).'&cancelled=1',
            'bill_to_forename' => $first,
            'bill_to_surname' => $last ?: $first,
            'bill_to_email' => $email,
            'bill_to_phone' => $intent->payer_phone ? '+'.ltrim($intent->payer_phone, '+') : '+243000000000',
            'bill_to_address_line1' => $intent->business->name ?: 'N/A',
            'bill_to_address_city' => 'Kinshasa',
            'bill_to_address_country' => 'CD',
        ];
        if (! $attempt->request) {
            $attempt->forceFill(['request' => $payload])->save();
        }

        [$bodyStr, $ts, $sig] = $this->signBody($payload);

        try {
            $response = $this->cardHttp()
                ->withHeaders(['X-API-Key' => (string) $this->cfg('card_api_key'), 'X-Timestamp' => $ts, 'X-Signature' => $sig])
                ->withBody($bodyStr, 'application/json')
                ->post('/api/v1/payment/orders');
        } catch (ConnectionException) {
            return InitiationResult::ambiguous('No answer from GoFreshPay card API; waiting for confirmation.');
        }

        $body = $response->json() ?? [];
        $data = $body['data'] ?? [];
        $uuid = $data['transaction_uuid'] ?? null;
        $link = $data['links'] ?? null;

        if ($response->successful() && is_string($uuid) && is_string($link)) {
            return InitiationResult::sent($uuid, ['redirect_url' => $link] + $data, 'Redirect the payer to the hosted checkout.');
        }

        $message = 'GoFreshPay card: '.($body['detail'] ?? $body['message'] ?? $response->reason() ?: 'malformed response');

        return $response->clientError() && $response->status() !== 429
            ? InitiationResult::failed($message, $body)
            : InitiationResult::ambiguous($message, $body);
    }

    public function parseNotification(Request $request): ProviderNotification
    {
        $raw = $request->getContent();
        $sigHeader = (string) $request->header('X-FreshPay-Signature', '');
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            throw new InvalidNotification('GoFreshPay card webhook body is not JSON.');
        }

        $eventType = $body['event_type'] ?? null;

        // PAYMENT_CANCELLATION is documented as unsigned; accept it only when signatures are missing.
        $isCancellation = $eventType === 'PAYMENT_CANCELLATION';
        if (! $isCancellation) {
            $this->verifyCardSignature($raw, $sigHeader);
        } elseif ($sigHeader !== '') {
            // Unexpected signature on a cancellation: verify it like a signed event to be safe.
            $this->verifyCardSignature($raw, $sigHeader);
        }

        $status = strtoupper((string) ($body['status'] ?? ''));
        $outcome = match (true) {
            $isCancellation => IntentStatus::Cancelled,
            $eventType === 'REFUND', $eventType === 'VOID' => null, // reconciliation only
            $status === 'SUCCESS' => IntentStatus::Succeeded,
            $status === 'FAILED' => IntentStatus::Failed,
            default => null,
        };

        $uuid = (string) ($body['transaction_uuid'] ?? '');
        $reference = $body['reference'] ?? null;
        $eventKey = $uuid !== ''
            ? $uuid.':'.($eventType ?? $status ?? 'payment')
            : (string) ($reference ?? '').':'.($eventType ?? $status ?? '');

        return new ProviderNotification(
            eventKey: $eventKey,
            eventType: $eventType ?? ('card.'.strtolower($status ?: 'event')),
            attemptId: $reference,
            providerReference: $uuid !== '' ? $uuid : null,
            outcome: $outcome,
            amount: isset($body['amount']) ? (int) round(((float) $body['amount']) * 100) : null,
            providerFee: null,
            operator: null,
            payerPhone: null,
            failureReason: $outcome === IntentStatus::Failed ? ($body['message'] ?? null) : null,
            payload: $body,
            currency: strtoupper((string) ($body['currency'] ?? '')) ?: null,
            referenceMustMatch: false,
        );
    }

    /** @return array{0:string,1:string,2:string} JSON body string, ISO timestamp, HMAC hex signature */
    private function signBody(array $payload): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ts = gmdate('Y-m-d\TH:i:s.v\Z');
        $sig = hash_hmac('sha256', $body.$ts, (string) $this->cfg('card_api_secret'));

        return [$body, $ts, $sig];
    }

    /**
     * @throws InvalidNotification
     */
    private function verifyCardSignature(string $raw, string $header): void
    {
        $secret = (string) $this->cfg('card_callback_secret');
        if ($secret === '') {
            throw new InvalidNotification('GoFreshPay card callback_secret is not configured.');
        }
        if ($header === '') {
            throw new InvalidNotification('GoFreshPay card webhook is missing its signature header.');
        }

        $parts = [];
        foreach (explode(',', $header) as $segment) {
            if (! str_contains($segment, '=')) {
                continue;
            }
            [$k, $v] = array_map('trim', explode('=', $segment, 2));
            $parts[$k] = $v;
        }
        $ts = $parts['t'] ?? '';
        $received = $parts['v1'] ?? '';
        if (! ctype_digit((string) $ts) || $received === '') {
            throw new InvalidNotification('GoFreshPay card signature header is malformed.');
        }

        $tolerance = (int) ($this->cfg('card_webhook_tolerance_seconds') ?? self::WEBHOOK_TOLERANCE);
        if (abs(time() - (int) $ts) > $tolerance) {
            throw new InvalidNotification('GoFreshPay card webhook timestamp is outside the replay window.');
        }

        $expected = hash_hmac('sha256', $ts.$raw, $secret);
        if (! hash_equals($expected, $received)) {
            throw new InvalidNotification('Bad GoFreshPay card webhook signature.');
        }
    }

    private function cardHttp(): PendingRequest
    {
        return Http::baseUrl((string) $this->cfg('card_base_url'))
            ->acceptJson()
            ->timeout((int) $this->cfg('timeout'));
    }
}
