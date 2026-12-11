<?php

namespace App\Domain\Payouts\Rails;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Providers\AzampayProvider;
use App\Domain\Collections\Providers\UsesProviderAccount;
use App\Domain\Payouts\Models\Payout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Azampay disbursement API (schema tag "Disbursement"): name lookup, disburse,
 * transaction status. Mobile wallets only: the schema's bankName enum is
 * tigo | airtel | azampesa, so M-Pesa, HaloPesa and bank accounts are paid by hand.
 *
 * Every request carries checksum = Base64(RSA-PKCS#1 v1.5(SHA-512(fields))). The PHP,
 * Java, Node and .NET samples use PKCS#1 v1.5; the Python and Go samples use OAEP,
 * which contradicts the text, so v1.5 it is. Azampay supplies the key and fields.
 */
class AzampayDisbursement implements DisbursementRail
{
    use UsesProviderAccount {
        forConnection as private copyForConnection;
    }

    public const BANKS = ['tigo' => 'tigo', 'airtel' => 'airtel', 'azampesa' => 'azampesa'];

    public function __construct(private AzampayProvider $azampay) {}

    /** Acts for the account, and signs in to Azampay with the same account's keys. */
    public function forConnection(?ProviderConnection $connection): static
    {
        $copy = $this->copyForConnection($connection);
        $copy->azampay = $this->azampay->forConnection($connection);

        return $copy;
    }

    public function code(): string
    {
        return 'azampay';
    }

    public function label(): string
    {
        return 'Azampay';
    }

    /** Null when Azampay can send this payout; otherwise why not. */
    public function cannotSend(Payout $payout): ?string
    {
        if (! $this->config('enabled')) {
            return 'Azampay disbursements are switched off.';
        }
        if (! $this->config('checksum_public_key') || ! $this->config('checksum_fields') || ! $this->config('source_account')) {
            return "Azampay's checksum key, checksum fields and NguzoPay's source wallet must be configured first.";
        }

        return $this->bankName($payout) ? null : 'Azampay pays Airtel Money, Mixx by Yas and AzamPesa wallets only.';
    }

    public function bankName(Payout $payout): ?string
    {
        return $payout->channel === 'mobile_money' && $payout->operator instanceof MobileOperator
            ? (self::BANKS[$payout->operator->value] ?? null)
            : null;
    }

    /** Whether a name lookup can be asked at all (key and fields configured). */
    public function lookupReady(): bool
    {
        return (bool) $this->config('checksum_public_key') && (bool) $this->config('lookup_checksum_fields');
    }

    /**
     * The name the wallet is registered to.
     *
     * @return array{ok: bool, name: ?string, message: ?string}
     */
    public function nameLookup(string $bankName, string $account): array
    {
        if (! $this->config('checksum_public_key') || ! $this->config('lookup_checksum_fields')) {
            return ['ok' => false, 'name' => null, 'message' => "Azampay's checksum key and name-lookup fields must be configured first."];
        }

        $body = ['bankName' => $bankName, 'accountNumber' => $account];
        $body['checksum'] = $this->checksum($body, $this->config('lookup_checksum_fields'));

        try {
            $response = $this->post('/api/v1/azampay/namelookup', $body);
        } catch (Throwable $e) {
            return ['ok' => false, 'name' => null, 'message' => 'Azampay did not answer: '.$e->getMessage()];
        }

        $data = (array) $response->json();
        $name = trim((string) ($data['name'] ?? trim(($data['fname'] ?? '').' '.($data['lname'] ?? ''))));
        $ok = $response->successful() && ($data['status'] ?? false) === true && $name !== '';

        return ['ok' => $ok, 'name' => $name ?: null, 'message' => $data['message'] ?? ($ok ? null : $response->reason())];
    }

    /**
     * Send the payout. Never re-sent automatically after an unclear answer: the
     * payout reference is the externalReferenceId, so Azampay refuses a duplicate.
     */
    public function disburse(Payout $payout): DisbursementResult
    {
        if ($reason = $this->cannotSend($payout)) {
            return DisbursementResult::refused($reason);
        }

        // Sign in first: if that fails, nothing reached Azampay (even on a timeout).
        try {
            $this->azampay->accessToken();
        } catch (Throwable $e) {
            return DisbursementResult::refused('Azampay sign-in failed; nothing was sent. '.$e->getMessage());
        }

        for ($try = 1; $try <= 2; $try++) {
            $body = $this->transferBody($payout);

            try {
                $response = $this->post('/api/v1/azampay/disburse', $body);
            } catch (ConnectionException) {
                return DisbursementResult::ambiguous('No answer from Azampay. Waiting for its callback; do not pay this by hand.');
            } catch (RuntimeException $e) {
                return DisbursementResult::refused($e->getMessage()); // sign-in failed: nothing was sent
            }

            $data = (array) $response->json();
            $message = (string) ($data['message'] ?? $response->reason());

            if ($response->successful() && ($data['success'] ?? false) && ! empty($data['pgReferenceId'])) {
                return DisbursementResult::sent((string) $data['pgReferenceId'], $message, $data);
            }
            // 402 "Request expired": dateInEpoch was stale. Rebuild and send once more.
            if ($response->status() === 402 && $try === 1) {
                continue;
            }
            // 403 "Duplicate External Reference Id": Azampay already has this payout.
            if ($response->status() === 403 || stripos($message, 'duplicate') !== false) {
                return DisbursementResult::duplicate('Azampay already has this payout ('.$message.'). Waiting for its callback.', $data);
            }
            if ($response->serverError()) {
                return DisbursementResult::ambiguous('Azampay: '.$message.'. Waiting for its callback; do not pay this by hand.', $data);
            }

            return DisbursementResult::refused('Azampay: '.$message, $data);
        }

        return DisbursementResult::refused('Azampay kept answering "Request expired". Check the server clock.');
    }

    /**
     * Ask Azampay how a sent payout ended.
     *
     * @return array{outcome: ?string, reference: ?string, message: ?string} outcome: success | failure | null (pending or unknown)
     */
    public function status(Payout $payout): array
    {
        $unknown = ['outcome' => null, 'reference' => null, 'message' => null];
        if (! $payout->provider_reference || ! ($bank = $this->bankName($payout))) {
            return $unknown;
        }

        try {
            $response = $this->send(fn (PendingRequest $http) => $http->get($this->config('status_path'), [
                'pgReferenceId' => $payout->provider_reference,
                'bankName' => $bank,
            ]));
        } catch (Throwable) {
            return $unknown;
        }

        $body = (array) $response->json();
        // "Transaction not found" on a recent payout is not a failure: keep waiting.
        if (! $response->successful() || ! ($body['success'] ?? false)) {
            return ['outcome' => null, 'reference' => null, 'message' => $body['message'] ?? null];
        }

        // The schema leaves data's shape open; read the usual status fields.
        $data = (array) ($body['data'] ?? []);
        $state = strtolower((string) (Arr::first(
            [$data['status'] ?? null, $data['transactionStatus'] ?? null, $data['Status'] ?? null, $data['transactionstatus'] ?? null],
            fn ($v) => is_scalar($v) && (string) $v !== '',
        ) ?? ''));

        return [
            'outcome' => match ($state) {
                'success', 'successful', 'completed', 'succeeded' => 'success',
                'failure', 'failed', 'fail', 'rejected', 'reversed' => 'failure',
                default => null,
            },
            'reference' => ($data['fspReferenceId'] ?? $data['mnoReference'] ?? null) ?: null,
            'message' => ($data['message'] ?? $body['message'] ?? null) ?: null,
        ];
    }

    /** The checksum over the configured fields of $body, joined in order. */
    public function checksum(array $body, array $fields): string
    {
        $string = implode('', array_map(fn (string $path) => $this->scalar(Arr::get($body, trim($path))), $fields));
        $key = openssl_pkey_get_public(str_replace('\n', "\n", (string) $this->config('checksum_public_key')));
        if (! $key || ! openssl_public_encrypt(hash('sha512', $string, true), $encrypted, $key, OPENSSL_PKCS1_PADDING)) {
            throw new RuntimeException("Azampay's checksum public key could not be used.");
        }

        return base64_encode($encrypted);
    }

    private function transferBody(Payout $payout): array
    {
        $body = [
            'source' => [
                'countryCode' => 'TZ',
                'fullName' => (string) $this->config('source_name'),
                'bankName' => (string) $this->config('source_bank'),
                'accountNumber' => (string) $this->config('source_account'),
                'currency' => 'TZS',
            ],
            'destination' => [
                'countryCode' => 'TZ',
                'fullName' => mb_substr($payout->recipient_name, 0, 100),
                'bankName' => $this->bankName($payout),
                'accountNumber' => $payout->recipient_account,
                'currency' => 'TZS',
            ],
            'transferDetails' => [
                'type' => (string) $this->config('transfer_type'),
                'amount' => $payout->amount,
                'dateInEpoch' => time(),
            ],
            'externalReferenceId' => $payout->reference, // ≤ 30 characters, unique per payout
            'remarks' => mb_substr($payout->narration ?: "NguzoPay payout {$payout->reference}", 0, 100),
            'additionalProperties' => ['business' => $payout->business?->code, 'kind' => $payout->kind],
        ];
        $body['checksum'] = $this->checksum($body, $this->config('checksum_fields'));

        return $body;
    }

    private function post(string $path, array $body): Response
    {
        return $this->send(fn (PendingRequest $http) => $http->post($path, $body));
    }

    /** Authenticated call with one token refresh on 401. */
    private function send(callable $call): Response
    {
        $response = $call($this->http($this->azampay->accessToken()));
        if ($response->status() === 401) {
            $response = $call($this->http($this->azampay->accessToken(fresh: true)));
        }

        return $response;
    }

    private function http(string $token): PendingRequest
    {
        return Http::baseUrl((string) $this->config('base_url'))->withToken($token)->acceptJson()->asJson()
            ->timeout((int) $this->cfg('timeout'));
    }

    private function scalar(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');
    }

    private function config(string $key): mixed
    {
        return $this->cfg("disbursement.{$key}");
    }
}
