<?php

namespace App\Domain\Collections\Providers;

use App\Domain\Collections\Enums\IntentStatus;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\PaymentAttempt;
use App\Domain\Collections\Models\PaymentIntent;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Azampay MNO checkout (USSD push). Notes and caveats: DEVELOPMENT_PLAN §4 "Azampay".
 */
class AzampayProvider implements BankCheckoutProvider, CollectionProvider
{
    use UsesProviderAccount;

    private const TOKEN_CACHE = 'azampay:token';

    private const KEY_CACHE = 'azampay:callback-public-key';

    public function code(): string
    {
        return 'azampay';
    }

    public function checkCredentials(): ?string
    {
        if (! $this->cfg('app_name') || ! $this->cfg('client_id') || ! $this->cfg('client_secret')) {
            return 'Enter the app name, client ID and client secret.';
        }

        try {
            $this->accessToken(fresh: true);
        } catch (Throwable $e) {
            return str_contains($e->getMessage(), 'rejected') ? 'Azampay refused these keys.' : 'Azampay did not answer. Try again.';
        }

        return null;
    }

    public function limits(): array
    {
        return ['min' => 100, 'max' => 5_000_000];
    }

    public function requiresOperator(): bool
    {
        return true;
    }

    public function initiate(PaymentAttempt $attempt, PaymentIntent $intent): InitiationResult
    {
        $operator = $intent->operator ?? MobileOperator::fromPhone($intent->payer_phone);
        if (! $operator) {
            return InitiationResult::failed("The payer's network is unknown.");
        }

        $payload = [
            'accountNumber' => $intent->payer_phone,
            // Azampay's samples send the amount as a string.
            'amount' => (string) $intent->amount,
            'currency' => 'TZS',
            'externalId' => $attempt->id,
            'provider' => $this->operatorName($operator),
            'additionalProperties' => ['intent_id' => $intent->id, 'merchant' => $intent->business->code],
        ];

        return $this->checkout('/azampay/mno/checkout', $payload);
    }

    public function bankCheckoutEnabled(): bool
    {
        return (bool) $this->cfg('bank_checkout');
    }

    /**
     * Debit the payer's CRDB or NMB account (Azampay "Bank Checkout"). The payer made the
     * one-time code in their bank's USSD menu; it goes to Azampay once and is never kept:
     * not in the attempt, not in logs, not in the stored response.
     */
    public function initiateBankCheckout(PaymentAttempt $attempt, PaymentIntent $intent, BankCheckout $checkout): InitiationResult
    {
        $payload = [
            'amount' => (string) $intent->amount,
            'currencyCode' => 'TZS',
            'merchantAccountNumber' => $checkout->accountNumber, // the payer's account (Azampay's naming)
            'merchantMobileNumber' => $intent->payer_phone,
            'merchantName' => $intent->customer?->name ? mb_substr($intent->customer->name, 0, 100) : null,
            'otp' => $checkout->otp(),
            'provider' => $checkout->bankName(),
            'referenceId' => $attempt->id,
            'additionalProperties' => ['intent_id' => $intent->id, 'merchant' => $intent->business->code],
        ];

        $result = $this->checkout('/azampay/bank/checkout', $payload, 'No answer from Azampay; waiting for the bank to confirm.');
        unset($payload);

        return $result;
    }

    /**
     * POST a checkout. Without a token nothing reaches the payer, so a sign-in failure is
     * definite even on a timeout. After that: success=false on a 200, or a 4xx, is definite;
     * a 5xx or timeout is ambiguous (the payer may still be charged; wait for the callback).
     */
    private function checkout(string $path, array $payload, string $noAnswer = 'No answer from Azampay; waiting for confirmation.'): InitiationResult
    {
        try {
            $token = $this->token();
        } catch (ConnectionException) {
            return InitiationResult::failed('Azampay could not be reached to sign in; nothing was sent.');
        } catch (RuntimeException $e) {
            return InitiationResult::failed($e->getMessage());
        }

        try {
            $response = $this->send(fn (PendingRequest $http) => $http->post($path, $payload), $token);
        } catch (ConnectionException) {
            return InitiationResult::ambiguous($noAnswer);
        } catch (RuntimeException $e) {
            // The token was refused on the retry after a 401: the request was not accepted.
            return InitiationResult::failed($e->getMessage());
        }

        // Never keep anything that echoes the one-time code.
        $body = array_diff_key((array) ($response->json() ?? []), array_flip(['otp', 'OTP', 'Otp']));

        if ($response->successful() && ($body['success'] ?? false)) {
            return InitiationResult::sent($body['transactionId'] ?? null, $body, $body['message'] ?? null);
        }

        $source = $response->successful() ? 'Azampay' : 'Azampay checkout (HTTP '.$response->status().')';
        $message = $source.': '.($body['message'] ?? $body['title'] ?? $response->reason());

        return $response->successful() || $response->clientError()
            ? InitiationResult::failed($message, $body)
            : InitiationResult::ambiguous($message, $body);
    }

    public function parseNotification(Request $request): ProviderNotification
    {
        $data = json_decode($request->getContent(), true) ?? $request->request->all();
        if (! is_array($data) || ! $data) {
            throw new InvalidNotification('Malformed Azampay notification.');
        }
        $data = array_change_key_case($data, CASE_LOWER);
        // Azampay echoes back `additionalProperties` as a JSON object. The
        // shape check used to reject any payload with a non-scalar field, so
        // every real callback was 401'd. Now we only enforce scalar on the
        // fields we actually read below.
        $scalarFields = ['reference', 'transid', 'externalreference', 'utilityref', 'transactionstatus', 'currency', 'amount', 'operator', 'msisdn', 'message', 'signature'];
        foreach ($scalarFields as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && ! is_scalar($data[$field])) {
                throw new InvalidNotification("Azampay field `{$field}` is not scalar.");
            }
        }
        $signature = (string) ($data['signature'] ?? '');

        if ($signature === '') {
            // Azampay's docs make the signature optional, and its sandbox sends none.
            $this->checkUnsigned($data, $request);
        } elseif (! $this->verify($data, $signature)) {
            throw new InvalidNotification('Bad Azampay signature.');
        }

        if (isset($data['amount']) && ! preg_match('/^[0-9]+(?:[.]0+)?$/D', (string) $data['amount'])) {
            throw new InvalidNotification('Invalid TZS amount.');
        }
        $status = strtolower((string) ($data['transactionstatus'] ?? ''));
        $reference = $data['reference'] ?? $data['transid'] ?? $data['externalreference'] ?? null;

        return new ProviderNotification(
            eventKey: ($reference ?? $data['utilityref'] ?? '').':'.$status,
            currency: isset($data['currency']) ? (string) $data['currency'] : null,
            eventType: 'checkout.'.$status,
            attemptId: $data['utilityref'] ?? null,
            providerReference: $reference,
            outcome: match ($status) {
                'success', 'successful', 'completed' => IntentStatus::Succeeded,
                'failure', 'failed', 'fail' => IntentStatus::Failed,
                default => null,
            },
            amount: isset($data['amount']) && is_numeric($data['amount']) ? (int) round((float) $data['amount']) : null,
            providerFee: null, // not reported; estimated from config until statements (P4)
            operator: MobileOperator::tryFromProvider($data['operator'] ?? null),
            payerPhone: isset($data['msisdn']) ? ltrim((string) $data['msisdn'], '+') : null,
            failureReason: in_array($status, ['success', 'successful', 'completed'], true) ? null : ($data['message'] ?? null),
            payload: array_diff_key($data, array_flip(['password', 'user'])),
        );
    }

    /**
     * Only explicitly configured non-production environments may use unsigned callbacks.
     */
    private function checkUnsigned(array $data, Request $request): void
    {
        if (app()->isProduction() || $this->cfg('require_signature')) {
            throw new InvalidNotification('Azampay callback has no signature.');
        }

        $ips = array_values(array_filter((array) $this->cfg('callback_ips')));
        if ($ips !== [] && ! in_array($request->ip(), $ips, true)) {
            throw new InvalidNotification('Unsigned Azampay callback from an address not in AZAMPAY_CALLBACK_IPS.');
        }

        $attempt = PaymentAttempt::with('intent')->find((string) ($data['utilityref'] ?? ''));
        if (! $attempt || $attempt->provider !== 'azampay' || $attempt->provider_connection_id !== $this->connection?->id
            || ! $attempt->status->isOpen() || ! $attempt->intent) {
            throw new InvalidNotification('Unsigned Azampay callback matches no open Azampay payment request.');
        }

        $status = strtolower((string) ($data['transactionstatus'] ?? ''));
        $amount = $data['amount'] ?? null;
        if (in_array($status, ['success', 'successful', 'completed'], true)
            && (! is_numeric($amount) || (int) round((float) $amount) !== $attempt->intent->amount)) {
            throw new InvalidNotification('Unsigned Azampay callback amount differs from the payment request.');
        }
    }

    /**
     * RSA-SHA256 (PKCS#1 v1.5) over the concatenated fields. Azampay's docs give two
     * different field lists, so the configured list is tried first, then the short one.
     * On failure the cached key is re-fetched once, as Azampay recommends.
     */
    private function verify(array $data, string $signature): bool
    {
        $raw = base64_decode($signature, true);
        if ($raw === false) {
            return false;
        }

        $candidates = array_unique([
            implode('', array_map(fn ($f) => (string) ($data[$f] ?? ''), $this->cfg('signature_fields'))),
            ($data['utilityref'] ?? '').($data['externalreference'] ?? ''),
        ]);

        foreach ([false, true] as $refresh) {
            $pem = $this->publicKey($refresh);
            if (! $pem || ! ($key = openssl_pkey_get_public($pem))) {
                continue;
            }
            foreach ($candidates as $signed) {
                if (openssl_verify($signed, $raw, $key, OPENSSL_ALGO_SHA256) === 1) {
                    return true;
                }
            }
            if ($this->cfg('public_key')) {
                break; // pinned key: nothing to refresh
            }
        }

        return false;
    }

    private function publicKey(bool $refresh): ?string
    {
        if ($pinned = $this->cfg('public_key')) {
            return str_replace('\n', "\n", (string) $pinned);
        }

        if ($refresh) {
            Cache::forget($this->accountCacheKey(self::KEY_CACHE));
        }

        return Cache::remember($this->accountCacheKey(self::KEY_CACHE), now()->addDay(), function () {
            try {
                $response = $this->send(fn (PendingRequest $http) => $http->get('/azampay/v1/public-key', ['format' => 'Pem']));
            } catch (Throwable) {
                return null;
            }

            return $response->successful() ? ($response->json('publicKey') ?: null) : null;
        }) ?: null;
    }

    /** Authenticated call with one token refresh on 401. */
    private function send(callable $call, ?string $token = null): Response
    {
        $response = $call($this->http($token ?? $this->token()));

        if ($response->status() === 401) {
            Cache::forget($this->accountCacheKey(self::TOKEN_CACHE));
            $response = $call($this->http($this->token()));
        }

        return $response;
    }

    private function http(string $token): PendingRequest
    {
        $config = $this->cfg();

        return Http::baseUrl($config['base_url'])
            ->withToken($token)
            ->withHeaders(['X-API-Key' => (string) $config['api_key']])
            ->acceptJson()->asJson()
            ->timeout($config['timeout']);
    }

    /**
     * The cached Azampay access token, shared with the disbursement client (same app
     * credentials). Throws when Azampay refuses the credentials or cannot be reached.
     */
    public function accessToken(bool $fresh = false): string
    {
        if ($fresh) {
            Cache::forget($this->accountCacheKey(self::TOKEN_CACHE));
        }

        return $this->token();
    }

    private function token(): string
    {
        $cached = Cache::get($this->accountCacheKey(self::TOKEN_CACHE));
        if ($cached) {
            return $cached;
        }

        $config = $this->cfg();
        $response = Http::baseUrl($config['auth_url'])->acceptJson()->asJson()->timeout($config['timeout'])
            ->post('/AppRegistration/GenerateToken', [
                'appName' => $config['app_name'],
                'clientId' => $config['client_id'],
                'clientSecret' => $config['client_secret'],
            ]);

        $token = $response->json('data.accessToken');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            // 423 = invalid app details or an expired client secret (Azampay schema).
            $why = $response->status() === 423 ? 'the client secret is invalid or expired' : 'HTTP '.$response->status();
            throw new RuntimeException('Azampay rejected '.$this->accountOwner()." credentials ({$why}).");
        }

        Cache::put($this->accountCacheKey(self::TOKEN_CACHE), $token, $this->tokenExpiry($response->json('data.expire')));

        return $token;
    }

    /**
     * The token response carries data.expire, but its type is not specified (the schema
     * says "object"). Accept a date or a lifetime in seconds; refresh 60 s early; never
     * cache longer than 24 h or shorter than 1 minute. Unknown: 50 minutes. A 401 always refreshes.
     */
    private function tokenExpiry(mixed $expire): DateTimeInterface
    {
        $at = null;
        if (is_numeric($expire)) {
            $value = (int) $expire;
            // Epoch seconds, or a lifetime in seconds.
            $at = $value > 1_000_000_000 ? now()->setTimestamp($value) : now()->addSeconds($value);
        } elseif (is_string($expire) && trim($expire) !== '') {
            try {
                $at = Carbon::parse($expire);
            } catch (Throwable) {
                $at = null;
            }
        }

        if (! $at) {
            return now()->addMinutes(50);
        }

        $at = Carbon::instance($at)->subSeconds(60);

        return $at->lt(now()->addMinute()) ? now()->addMinute() : ($at->gt(now()->addDay()) ? now()->addDay() : $at);
    }

    private function operatorName(MobileOperator $operator): string
    {
        return match ($operator) {
            MobileOperator::Mpesa => 'Mpesa',
            MobileOperator::Airtel => 'Airtel',
            MobileOperator::Tigo => 'Tigo',
            MobileOperator::Halopesa => 'Halopesa',
            MobileOperator::Azampesa => 'Azampesa',
        };
    }
}
