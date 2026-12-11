<?php

namespace App\Domain\Payouts\Rails;

use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Providers\UsesProviderAccount;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Support\TanzanianBanks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Snippe payouts (API 2026-01-25, D-042): POST /v1/payouts/send to Airtel Money,
 * Mixx by Yas, HaloPesa and 40+ banks, paid from NguzoPay's Snippe balance.
 * The Idempotency-Key is the payout reference and the body is rebuilt the same
 * way every time, so an unclear send can be repeated safely for 24 hours: Snippe
 * answers with the original payout instead of paying twice.
 */
class SnippeDisbursement implements DisbursementRail
{
    use UsesProviderAccount;

    /** Snippe's payout networks. M-Pesa is not one of them (collections only). */
    public const NETWORKS = [
        MobileOperator::Airtel->value => 'Airtel',
        MobileOperator::Tigo->value => 'Tigo',
        MobileOperator::Halopesa->value => 'Halopesa',
    ];

    /** Snippe keeps an Idempotency-Key for 24 hours; repeat a send only well inside that. */
    private const REPLAY_HOURS = 23;

    public function code(): string
    {
        return 'snippe';
    }

    public function label(): string
    {
        return 'Snippe';
    }

    public function cannotSend(Payout $payout): ?string
    {
        if (! $this->config('payouts_enabled')) {
            return 'Snippe payouts are switched off (SNIPPE_PAYOUTS_ENABLED).';
        }
        if (! $this->config('api_key')) {
            return "Snippe's API key is not configured.";
        }
        if ($payout->amount < (int) $this->config('payout_min')) {
            return 'Snippe pays out TZS '.number_format((int) $this->config('payout_min')).' or more.';
        }
        if ($payout->channel === 'bank') {
            return TanzanianBanks::codeFor($payout->bank_name) ? null : "Snippe does not know the bank \"{$payout->bank_name}\". Pick it from the bank list.";
        }

        return $this->network($payout) ? null : 'Snippe pays Airtel Money, Mixx by Yas and HaloPesa wallets and bank accounts (not M-Pesa or AzamPesa).';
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
        $learnt = null;

        // The send had no clear answer: repeat it with the same key to learn Snippe's reference.
        if (! $payout->provider_reference) {
            if (! $payout->rail_sent_at || $payout->rail_sent_at->lt(now()->subHours(self::REPLAY_HOURS))) {
                return ['message' => 'No Snippe reference; check the payout in the Snippe dashboard.'] + $unknown;
            }
            $replay = $this->send($payout);
            if ($replay->state !== 'sent') {
                return ['outcome' => null, 'reference' => null, 'message' => $replay->message];
            }
            $learnt = $replay->reference;
        }

        $reference = $payout->provider_reference ?? $learnt;

        try {
            $response = $this->http()->get('/v1/payouts/'.rawurlencode((string) $reference));
        } catch (ConnectionException) {
            return ['provider_reference' => $learnt] + $unknown;
        }

        $data = $response->json('data');
        if (! $response->successful() || ! is_array($data)) {
            return ['provider_reference' => $learnt, 'message' => $response->json('message')] + $unknown;
        }

        // Only trust a status that is about exactly this payout.
        $amount = is_array($data['amount'] ?? null) ? ($data['amount']['value'] ?? null) : ($data['amount'] ?? null);
        if (($data['reference'] ?? null) !== $reference || (int) $amount !== $payout->amount) {
            return ['provider_reference' => $learnt, 'message' => 'Snippe status does not match this payout.'] + $unknown;
        }

        $fee = $data['fees']['value'] ?? $data['fee_amount'] ?? null;

        return [
            'outcome' => match (strtolower((string) ($data['status'] ?? ''))) {
                'completed' => 'success',
                'failed' => 'failure',
                'reversed' => 'reversed',
                default => null,
            },
            'reference' => ($data['external_reference'] ?? null) ?: null,
            'message' => ($data['failure_reason'] ?? null) ?: null,
            'provider_reference' => $learnt,
            'fee' => $fee !== null ? (int) $fee : null,
        ];
    }

    /** NguzoPay's Snippe balance: what payouts are paid from. */
    public function balance(): ?int
    {
        try {
            $response = $this->http()->get('/v1/payments/balance');
        } catch (ConnectionException) {
            return null;
        }

        $value = $response->json('data.available.value');

        return $response->successful() && is_numeric($value) ? (int) $value : null;
    }

    public function network(Payout $payout): ?string
    {
        return $payout->channel === 'mobile_money' && $payout->operator instanceof MobileOperator
            ? (self::NETWORKS[$payout->operator->value] ?? null)
            : null;
    }

    /** Same payout → same body, always (Snippe refuses a reused key with a different body). */
    public function body(Payout $payout): array
    {
        $recipient = $payout->channel === 'bank'
            ? ['channel' => 'bank', 'recipient_bank' => TanzanianBanks::codeFor($payout->bank_name), 'recipient_account' => $payout->recipient_account]
            : ['channel' => 'mobile', 'recipient_phone' => $payout->recipient_account];

        return ['amount' => $payout->amount] + $recipient + [
            'recipient_name' => mb_substr($payout->recipient_name, 0, 100),
            'narration' => mb_substr($payout->narration ?: "NguzoPay payout {$payout->reference}", 0, 100),
            'webhook_url' => $this->callbackUrl('snippe-payouts'),
            'metadata' => ['payout_reference' => $payout->reference, 'business' => $payout->business?->code, 'kind' => $payout->kind]
                // Saved recipients (D-050): their staff or supplier number shows in Snippe's dashboard.
                + ($payout->beneficiary_id ? array_filter(['beneficiary' => $payout->beneficiary?->reference ?: $payout->beneficiary_id]) : []),
        ];
    }

    private function send(Payout $payout): DisbursementResult
    {
        try {
            // PO + 10 characters: inside Snippe's 30-character key limit (a longer key is a 500 PAY_001).
            $response = $this->http()->withHeaders(['Idempotency-Key' => $payout->reference])->post('/v1/payouts/send', $this->body($payout));
        } catch (ConnectionException) {
            return DisbursementResult::ambiguous('No answer from Snippe. It is asked again with the same key; do not pay this by hand.');
        }

        $body = (array) $response->json();
        $data = (array) ($body['data'] ?? []);
        $message = (string) ($body['message'] ?? $response->reason());

        if ($response->successful() && ! empty($data['reference'])) {
            $fee = $data['fees']['value'] ?? $data['fee_amount'] ?? null;

            return DisbursementResult::sent((string) $data['reference'], 'Accepted by Snippe'.($fee !== null ? ' (Snippe fee TZS '.number_format((int) $fee).')' : '').'.', $body);
        }

        return $this->failure($response, $message, $body);
    }

    private function failure(Response $response, string $message, array $body): DisbursementResult
    {
        $code = (string) ($body['error_code'] ?? '');

        // Snippe reports "insufficient balance" as a 500 payment_failed before reserving anything.
        if ($code === 'payment_failed' && stripos($message, 'insufficient balance') !== false) {
            return DisbursementResult::refused('Snippe: '.$message.'. Top up the Snippe balance, then send again.', $body);
        }
        // Validation, auth and scope errors: definitely not sent.
        if ($response->clientError() && ! in_array($response->status(), [409, 422, 429], true)) {
            return DisbursementResult::refused('Snippe: '.$message, $body);
        }

        // 422: this key was used with another body, so a payout may exist. 409/429/5xx/2xx without a reference: unclear.
        return DisbursementResult::ambiguous('Snippe: '.$message.'. Waiting for Snippe; do not pay this by hand.', $body);
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl((string) $this->config('base_url'))
            ->withToken((string) $this->config('api_key'))
            ->acceptJson()->asJson()
            ->timeout((int) $this->config('timeout'));
    }

    private function config(string $key): mixed
    {
        return $this->cfg($key);
    }
}
