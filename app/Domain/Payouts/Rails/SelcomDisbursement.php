<?php

namespace App\Domain\Payouts\Rails;

use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Providers\UsesProviderAccount;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Support\TanzanianBanks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Selcom utility-payment API (P3): mobile wallets (every Tanzanian operator)
 * and bank accounts, paid from NguzoPay's Selcom float balance.
 *
 * Requests are HMAC-signed exactly like SelcomProvider's collection calls:
 * HS256 over "timestamp=<ts>&k1=v1&k2=v2" in Signed-Fields order, keyed
 * with the API secret. The transid is the payout reference, so Selcom
 * refuses a duplicate and an unclear send can be repeated safely.
 *
 * Selcom's callback for disbursements is unsigned — the outcome is read
 * back from the status endpoint, same rule as AzampayDisbursement.
 */
class SelcomDisbursement implements DisbursementRail
{
    use UsesProviderAccount;

    /** Selcom's result codes: 000 success; 111/927 in progress; 999 ambiguous; anything else failed. */
    private const IN_PROGRESS = ['111', '927'];

    private const AMBIGUOUS = '999';

    /** Selcom's transid limit matches the collection flow (≤ 30 chars). */
    private const TRANSID_MAX = 30;

    public function code(): string
    {
        return 'selcom';
    }

    public function label(): string
    {
        return 'Selcom';
    }

    public function cannotSend(Payout $payout): ?string
    {
        if (! $this->config('enabled')) {
            return 'Selcom payouts are switched off (SELCOM_PAYOUTS_ENABLED).';
        }
        if (! $this->cfg('vendor') || ! $this->cfg('api_key') || ! $this->cfg('api_secret')) {
            return "Selcom's vendor id, API key and API secret must be configured first.";
        }
        if ($payout->amount < (int) $this->config('payout_min')) {
            return 'Selcom pays out TZS '.number_format((int) $this->config('payout_min')).' or more.';
        }
        if (strlen((string) $payout->reference) > self::TRANSID_MAX) {
            return "Selcom's transaction id is at most ".self::TRANSID_MAX.' characters.';
        }
        if ($payout->channel === 'bank') {
            return TanzanianBanks::codeFor($payout->bank_name) ? null : "Selcom does not know the bank \"{$payout->bank_name}\". Pick it from the bank list.";
        }

        return $this->walletCode($payout) ? null : 'Selcom pays mobile wallets and Tanzanian bank accounts; pick a known operator or bank.';
    }

    public function disburse(Payout $payout): DisbursementResult
    {
        if ($reason = $this->cannotSend($payout)) {
            return DisbursementResult::refused($reason);
        }

        return $this->send($payout);
    }

    public function status(Payout $payout): array
    {
        $unknown = ['outcome' => null, 'reference' => null, 'message' => null];

        try {
            $response = $this->call('get', (string) $this->config('status_path'), ['transid' => $payout->reference]);
        } catch (ConnectionException) {
            return $unknown;
        }

        $body = (array) $response->json();
        $code = (string) ($body['resultcode'] ?? '');

        if (! $response->successful() || $code !== '000') {
            // "Transaction not found" on a recent payout is not a failure: keep waiting.
            return ['outcome' => null, 'reference' => null, 'message' => $body['message'] ?? null];
        }

        $data = $this->firstRow($body);
        $amount = is_numeric($data['amount'] ?? null) ? (int) round((float) $data['amount']) : null;

        // Only trust a status that is about exactly this payout.
        if ((string) ($data['transid'] ?? $data['reference'] ?? '') !== (string) $payout->reference || ($amount !== null && $amount !== (int) $payout->amount)) {
            return ['outcome' => null, 'reference' => null, 'message' => 'Selcom status does not match this payout.'];
        }

        $state = strtoupper((string) ($data['payment_status'] ?? $data['transaction_status'] ?? ''));
        $fee = $data['fee'] ?? $data['fee_amount'] ?? null;
        $railRef = ($data['reference'] ?? $data['receipt'] ?? null) ?: null;

        return [
            'outcome' => match ($state) {
                'COMPLETED', 'COMPLETE', 'SUCCESS', 'SUCCESSFUL' => 'success',
                'FAILED', 'FAIL', 'REJECTED', 'CANCELLED' => 'failure',
                'REVERSED' => 'reversed',
                default => null,
            },
            'reference' => $railRef,
            'message' => ($data['message'] ?? $body['message'] ?? null) ?: null,
            'fee' => is_numeric($fee) ? (int) $fee : null,
            // Learnt from the status endpoint after an unclear send: confirmFromRail saves it.
            'provider_reference' => $payout->provider_reference ? null : $railRef,
        ];
    }

    /** The Selcom utility code for a mobile-money destination; null when the operator is unknown. */
    public function walletCode(Payout $payout): ?string
    {
        if ($payout->channel !== 'mobile_money' || ! $payout->operator instanceof MobileOperator) {
            return null;
        }
        $codes = (array) $this->config('wallet_codes');
        $value = $codes[$payout->operator->value] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Same payout → same body, so Selcom treats a repeat as a duplicate. */
    public function body(Payout $payout): array
    {
        $destination = $payout->channel === 'bank'
            ? [
                'utilitycode' => 'BANK',
                'utilityref' => TanzanianBanks::codeFor($payout->bank_name),
                'account_number' => (string) $payout->recipient_account,
            ]
            : [
                'utilitycode' => $this->walletCode($payout),
                'utilityref' => (string) $payout->recipient_account,
                'msisdn' => (string) $payout->recipient_account,
            ];

        return [
            'vendor' => (string) $this->cfg('vendor'),
            'transid' => (string) $payout->reference,
            'amount' => (int) $payout->amount,
            'currency' => 'TZS',
            'recipient_name' => mb_substr($payout->recipient_name, 0, 100),
            'narration' => mb_substr($payout->narration ?: "NguzoPay payout {$payout->reference}", 0, 100),
            'webhook' => base64_encode($this->callbackUrl('selcom-payouts')),
        ] + $destination;
    }

    private function send(Payout $payout): DisbursementResult
    {
        $path = (string) $this->config($payout->channel === 'bank' ? 'bank_path' : 'mobile_path');

        try {
            $response = $this->call('post', $path, $this->body($payout));
        } catch (ConnectionException) {
            return DisbursementResult::ambiguous('No answer from Selcom. Waiting for its callback; do not pay this by hand.');
        }

        $body = (array) $response->json();
        $code = (string) ($body['resultcode'] ?? '');
        $message = (string) ($body['message'] ?? $response->reason());
        $data = $this->firstRow($body);
        $reference = trim((string) ($data['reference'] ?? $data['receipt'] ?? ''));

        if ($code === '000') {
            return DisbursementResult::sent($reference ?: (string) $payout->reference, 'Accepted by Selcom.', $body);
        }
        if (in_array($code, self::IN_PROGRESS, true)) {
            return DisbursementResult::sent($reference ?: (string) $payout->reference, 'Selcom is processing the payout.', $body);
        }
        if ($code === self::AMBIGUOUS || $response->serverError()) {
            return DisbursementResult::ambiguous('Selcom: '.$message.'. Waiting for Selcom; do not pay this by hand.', $body);
        }
        // 422/duplicate: Selcom already has this payout reference.
        if ($response->status() === 422 || stripos($message, 'duplicate') !== false || stripos($message, 'exist') !== false) {
            return DisbursementResult::duplicate('Selcom already has this payout ('.$message.'). Waiting for its callback.', $body);
        }
        // Validation and auth errors are definite.
        if ($response->clientError() && ! in_array($response->status(), [409, 429], true)) {
            return DisbursementResult::refused('Selcom: '.$message, $body);
        }

        return DisbursementResult::ambiguous('Selcom: '.$message.'. Waiting for Selcom; do not pay this by hand.', $body);
    }

    /**
     * Signed call, same shape as SelcomProvider. POST sends JSON; GET and DELETE
     * send the same fields as the query string.
     */
    private function call(string $method, string $path, array $data): Response
    {
        $timestamp = now('Africa/Dar_es_Salaam')->format('c');
        $fields = array_keys($data);

        $signed = 'timestamp='.$timestamp;
        foreach ($fields as $field) {
            $signed .= '&'.$field.'='.$this->scalar($data[$field]);
        }

        $http = Http::baseUrl((string) $this->cfg('base_url'))
            ->acceptJson()->asJson()
            ->timeout((int) $this->cfg('timeout'))
            ->withHeaders([
                'Authorization' => 'SELCOM '.base64_encode((string) $this->cfg('api_key')),
                'Digest-Method' => 'HS256',
                'Digest' => base64_encode(hash_hmac('sha256', $signed, (string) $this->cfg('api_secret'), true)),
                'Timestamp' => $timestamp,
                'Signed-Fields' => implode(',', $fields),
            ]);

        return match ($method) {
            'post' => $http->post($path, $data),
            'get' => $http->get($path, $data),
            'delete' => $http->delete($path.'?'.http_build_query($data)),
        };
    }

    private function firstRow(array $body): array
    {
        if (isset($body['data']) && is_array($body['data'])) {
            $data = $body['data'];
            if (array_is_list($data)) {
                return is_array($data[0] ?? null) ? $data[0] : [];
            }

            return $data;
        }

        return $body;
    }

    private function scalar(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');
    }

    /** Null is only ever a disbursement setting; other settings live under `nguzopay.payments.selcom`. */
    private function config(string $key): mixed
    {
        return $this->cfg("disbursement.{$key}");
    }

    /** Settings carry over from the collection provider's config block. */
    protected function accountConfigKey(): string
    {
        return 'selcom';
    }
}
