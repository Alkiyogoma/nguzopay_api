<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * GoFreshPay / Moko Afrika — Mobile Money collections and payouts for DRC (D-050).
 *
 * One endpoint (POST /api/v1/gateway) discriminated by `action`:
 *   debit  — collection (STK push), customer → merchant
 *   credit — withdrawal (payout), merchant → customer
 *   verify — status lookup by `reference` or `Transaction_id`
 *
 * Auth is body-based: merchant_id + merchant_secrete (sic, trailing "e" is intentional).
 * Phones are `243XXXXXXXXX` (no "+"). Currencies: CDF, USD.
 *
 * Webhooks hit the shared /api/v1/webhooks/{gofreshpay}[/{token}] route. Plain JSON
 * by default; AES-128-CBC + HMAC-SHA256 when `mm_aes_key` and `mm_hmac_key` are
 * both set for the account (opt-in on the Moko side).
 */
class GoFreshPayProvider implements CollectionProvider, RecoverableProvider
{
    use UsesProviderAccount;

    public function code(): string
    {
        return 'gofreshpay';
    }

    public function checkCredentials(): ?string
    {
        if (! $this->cfg('mm_merchant_id') || ! $this->cfg('mm_merchant_secrete')) {
            return 'Enter the Moko merchant ID and secret.';
        }

        // Moko has no dedicated balance / ping endpoint. A verify on a reference it will not
        // find is the cheapest harmless call: the API still authenticates and answers with a 2xx.
        try {
            $response = $this->http()->post('/api/v1/gateway', [
                'merchant_id' => (string) $this->cfg('mm_merchant_id'),
                'merchant_secrete' => (string) $this->cfg('mm_merchant_secrete'),
                'action' => 'verify',
                'reference' => 'ping-'.bin2hex(random_bytes(6)),
            ]);
        } catch (ConnectionException) {
            return 'GoFreshPay did not answer. Try again.';
        }

        if ($response->successful()) {
            return null; // "Transaction not found" still means our keys are valid.
        }

        return match ($response->status()) {
            401, 403 => 'GoFreshPay refused these credentials.',
            default => 'GoFreshPay answered '.$response->status().'. Try again.',
        };
    }

    public function limits(): array
    {
        // Min values are per currency (declared in config); report a sane fall-back in minor units.
        return ['min' => 1, 'max' => PHP_INT_MAX];
    }

    public function requiresOperator(): bool
    {
        return true; // GoFreshPay wants `method` named; it does not infer it from the number.
    }

    public function maxPendingMinutes(): int
    {
        // Moko does not publish a hard TTL for MM. Keep it long enough to clear across telco retries.
        return 60;
    }

    public function canReplayInitiation(): bool
    {
        // No idempotency key: the same `reference` twice returns an error on Moko's side.
        // The reconciler uses verify() to recover instead.
        return false;
    }

    public function initiate(PaymentAttempt $attempt, PaymentIntent $intent): InitiationResult
    {
        if (! $this->currencySupported($intent->currency)) {
            return InitiationResult::failed(
                "GoFreshPay does not accept {$intent->currency}. Allowed: ".implode(', ', $this->supportedCurrencies())
            );
        }

        $method = $this->operatorKey($intent->operator);
        if ($method === null) {
            return InitiationResult::failed('GoFreshPay needs the payer network (M-Pesa, Orange, Airtel or Afrimoney).');
        }

        $phone = $this->drcPhone($intent->payer_phone);
        if ($phone === null) {
            return InitiationResult::failed('GoFreshPay only accepts DRC numbers (243XXXXXXXXX).');
        }

        [$first, $last] = $intent->customer->nameParts();
        $email = $intent->customer->email
            ?: ($intent->business->email ?: (string) $this->cfg('fallback_email'));

        $payload = $attempt->request ?: [
            'merchant_id' => (string) $this->cfg('mm_merchant_id'),
            'merchant_secrete' => (string) $this->cfg('mm_merchant_secrete'),
            'action' => 'debit',
            'method' => $method,
            'amount' => (string) $intent->amount, // minor units; Moko accepts a numeric string
            'currency' => $intent->currency,
            'customer_number' => $phone,
            'reference' => $attempt->id,
            'firstname' => $first,
            'lastname' => $last,
            'email' => $email,
            'callback_url' => $this->callbackUrl('gofreshpay'),
        ];
        if (! $attempt->request) {
            $attempt->forceFill(['request' => $payload])->save();
        }

        try {
            $response = $this->http()->post('/api/v1/gateway', $payload);
        } catch (ConnectionException) {
            return InitiationResult::ambiguous('No answer from GoFreshPay; waiting for confirmation.');
        }

        $body = $response->json() ?? [];
        $providerRef = $body['Transaction_id'] ?? null;
        $status = strtolower((string) ($body['Status'] ?? ''));

        if ($response->successful() && $status === 'success' && is_string($providerRef) && $providerRef !== '') {
            return InitiationResult::sent($providerRef, $body, (string) ($body['Comment'] ?? 'Push sent to payer.'));
        }

        $message = 'GoFreshPay: '.($body['Comment'] ?? $body['message'] ?? $response->reason() ?: 'malformed response');

        if ($response->successful()) {
            return InitiationResult::ambiguous($message, $body);
        }

        // 4xx (auth / validation) is definite. 429 / 5xx may still have landed on Moko's side.
        return $response->clientError() && $response->status() !== 429
            ? InitiationResult::failed($message, $body)
            : InitiationResult::ambiguous($message, $body);
    }

    public function fetchStatus(PaymentAttempt $attempt, PaymentIntent $intent): ?ProviderNotification
    {
        $reference = $attempt->provider_reference ?: $attempt->id;

        try {
            $response = $this->http()->post('/api/v1/gateway', [
                'merchant_id' => (string) $this->cfg('mm_merchant_id'),
                'merchant_secrete' => (string) $this->cfg('mm_merchant_secrete'),
                'action' => 'verify',
                'reference' => $reference,
            ]);
        } catch (ConnectionException) {
            return null;
        }

        $data = $response->json();
        if (! $response->successful() || ! is_array($data) || ($data['Trans_Status'] ?? null) === null) {
            return null;
        }

        // Never trust a verify answer that is not about this exact payment.
        if ($data['Reference'] !== $attempt->id && $data['Transaction_id'] !== $attempt->provider_reference) {
            Log::warning('GoFreshPay verify does not match the saved payment', ['attempt' => $attempt->id]);

            return null;
        }
        if ($this->normaliseCurrency($data['Currency'] ?? null) !== $intent->currency
            || abs(((float) $data['Amount']) - $intent->amount) > 0.0001) {
            Log::warning('GoFreshPay verify amount/currency mismatch', ['attempt' => $attempt->id]);

            return null;
        }

        $outcome = $this->outcome($data['Trans_Status'] ?? null);
        if ($outcome === null) {
            return null;
        }

        return new ProviderNotification(
            eventKey: 'status:'.($data['Transaction_id'] ?? $reference).':'.$outcome->value,
            eventType: 'verify.'.strtolower((string) $data['Trans_Status']),
            attemptId: $attempt->id,
            providerReference: $data['Transaction_id'] ?? $attempt->provider_reference,
            outcome: $outcome,
            amount: (int) $data['Amount'],
            providerFee: null,
            operator: MobileOperator::tryFromProvider($data['Method'] ?? null),
            payerPhone: isset($data['Customer_result']) ? (string) $data['Customer_result'] : null,
            failureReason: $outcome === IntentStatus::Failed ? ($data['Trans_Status_Description'] ?? null) : null,
            payload: $data,
            currency: $this->normaliseCurrency($data['Currency'] ?? null),
        );
    }

    public function resendPush(PaymentAttempt $attempt, PaymentIntent $intent): bool
    {
        // Moko has no explicit "resend push" endpoint. Payers can retry on their phone; otherwise
        // a fresh attempt must be made with a new reference.
        return false;
    }

    /**
     * Verify a GoFreshPay MM callback and decode its body. Supports both the plain-JSON
     * payload and the opt-in AES-128-CBC + HMAC-SHA256 envelope.
     *
     * @throws InvalidNotification
     */
    public function verifiedBody(Request $request): array
    {
        $raw = $request->getContent();
        if ($raw === '') {
            throw new InvalidNotification('GoFreshPay webhook body is empty.');
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            throw new InvalidNotification('GoFreshPay webhook body is not JSON.');
        }

        $aesKey = (string) $this->cfg('mm_aes_key');
        $hmacKey = (string) $this->cfg('mm_hmac_key');
        $hasEnvelope = isset($decoded['data']) && is_string($decoded['data']);
        $signature = (string) $request->header('X-Signature', '');

        if ($hasEnvelope || $signature !== '') {
            // Encrypted mode: both keys and header are required.
            if ($aesKey === '' || $hmacKey === '' || $signature === '' || ! $hasEnvelope) {
                throw new InvalidNotification('GoFreshPay webhook is encrypted but keys or signature are missing.');
            }

            $expected = hash_hmac('sha256', $decoded['data'], $hmacKey);
            if (! hash_equals($expected, $signature)) {
                throw new InvalidNotification('Bad GoFreshPay webhook signature.');
            }

            return $this->decryptEnvelope($decoded['data'], $aesKey);
        }

        // Plain mode: keys MUST NOT be configured, else the account is in encrypted mode and this
        // request is suspect (the payload is unsigned and could be a forgery).
        if ($aesKey !== '' || $hmacKey !== '') {
            throw new InvalidNotification('GoFreshPay webhook is unsigned but encryption is enabled.');
        }

        return $decoded;
    }

    public function parseNotification(Request $request): ProviderNotification
    {
        $body = $this->verifiedBody($request);

        $transStatus = $body['Trans_Status'] ?? null;
        $outcome = $this->outcome($transStatus);
        $providerRef = (string) ($body['PayDRC_Reference'] ?? $body['Transaction_id'] ?? '');
        $action = strtolower((string) ($body['Action'] ?? 'debit'));

        return new ProviderNotification(
            eventKey: $providerRef !== ''
                ? $providerRef.':'.strtolower((string) $transStatus)
                : ($body['Reference'] ?? '').':'.strtolower((string) $transStatus),
            eventType: $action.'.'.strtolower((string) $transStatus),
            attemptId: $body['Reference'] ?? null,
            providerReference: $providerRef !== '' ? $providerRef : null,
            // Payouts (credit) do not drive intent state here; the collections path has nothing to do.
            outcome: $action === 'credit' ? null : $outcome,
            amount: isset($body['Amount']) ? (int) $body['Amount'] : null,
            providerFee: null,
            operator: MobileOperator::tryFromProvider($body['Method'] ?? null),
            payerPhone: isset($body['Customer_Details']) ? (string) $body['Customer_Details'] : null,
            failureReason: $outcome === IntentStatus::Failed ? ($body['Trans_Status_Description'] ?? null) : null,
            payload: $body,
            currency: $this->normaliseCurrency($body['Currency'] ?? null),
            referenceMustMatch: false,
        );
    }

    /** AES-128-CBC, IV equal to the key, PKCS7 padding (per Moko's docs). */
    private function decryptEnvelope(string $base64, string $aesKey): array
    {
        $cipher = base64_decode($base64, true);
        if ($cipher === false || strlen($aesKey) !== 16) {
            throw new InvalidNotification('GoFreshPay webhook: cannot decode the ciphertext or AES key is not 16 bytes.');
        }

        $plain = openssl_decrypt($cipher, 'AES-128-CBC', $aesKey, OPENSSL_RAW_DATA, $aesKey);
        if ($plain === false) {
            throw new InvalidNotification('GoFreshPay webhook: AES decryption failed.');
        }

        $body = json_decode($plain, true);
        if (! is_array($body)) {
            throw new InvalidNotification('GoFreshPay webhook: decrypted payload is not JSON.');
        }

        return $body;
    }

    private function outcome(?string $transStatus): ?IntentStatus
    {
        return match (strtolower((string) $transStatus)) {
            'successful', 'success' => IntentStatus::Succeeded,
            'failed', 'failure', 'declined' => IntentStatus::Failed,
            default => null, // pending — wait for the next callback
        };
    }

    private function supportedCurrencies(): array
    {
        $cfg = (array) $this->cfg('currencies');

        return array_values(array_map('strtoupper', $cfg));
    }

    private function currencySupported(string $currency): bool
    {
        return in_array(strtoupper($currency), $this->supportedCurrencies(), true);
    }

    private function operatorKey(?MobileOperator $operator): ?string
    {
        if ($operator === null) {
            return null;
        }

        $allowed = (array) $this->cfg('operators');
        $key = match ($operator) {
            MobileOperator::Mpesa => 'mpesa',
            MobileOperator::Airtel => 'airtel',
            MobileOperator::Orange => 'orange',
            MobileOperator::Afrimoney => 'afrimoney',
            default => null, // Tigo/HaloPesa/AzamPesa are Tanzania-only
        };

        return $key !== null && in_array($key, $allowed, true) ? $key : null;
    }

    /** Return a DRC MSISDN as `243XXXXXXXXX`, or null when the number is clearly not one. */
    private function drcPhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === null || $digits === '') {
            return null;
        }
        if (str_starts_with($digits, '243') && strlen($digits) === 12) {
            return $digits;
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 10) {
            return '243'.substr($digits, 1);
        }
        if (strlen($digits) === 9) {
            return '243'.$digits;
        }

        return null;
    }

    private function normaliseCurrency(?string $currency): ?string
    {
        if ($currency === null) {
            return null;
        }

        return strtoupper($currency) === 'USD' || strtoupper($currency) === 'CDF' ? strtoupper($currency) : null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) $this->cfg('mm_base_url'))
            ->acceptJson()
            ->asJson()
            ->timeout((int) $this->cfg('timeout'));
    }
}
