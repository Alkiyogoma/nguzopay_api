<?php

namespace App\Domain\Payouts\Services;

use App\Domain\Business\Enums\BusinessStatus;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\Settlement;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Ledger\Enums\AccountType;
use App\Domain\Ledger\Services\Ledger;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Models\SettlementAccount;
use App\Domain\Payouts\Rails\AzampayDisbursement;
use App\Domain\Payouts\Rails\DisbursementRail;
use App\Domain\Payouts\Rails\SelcomDisbursement;
use App\Domain\Payouts\Rails\SnippeDisbursement;
use App\Domain\Payouts\Support\TanzanianBanks;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Withdrawals (D-027). The merchant can withdraw what NguzoPay owes it (the
 * merchant_payable ledger balance) minus withdrawals already requested. Until
 * the payout rails (P3), NGUZO finance pays each request and records the
 * transfer reference; only then does the ledger move.
 */
class PayoutService
{
    public function __construct(
        private readonly Ledger $ledger,
        private readonly AuditLogger $audit,
        private readonly AzampayDisbursement $disbursement,
        private readonly SnippeDisbursement $snippe,
        private readonly SelcomDisbursement $selcom,
        private readonly ProviderAccounts $accounts,
    ) {}

    /** @return array<string, DisbursementRail> */
    public function rails(): array
    {
        return ['azampay' => $this->disbursement, 'snippe' => $this->snippe, 'selcom' => $this->selcom];
    }

    /** The rail acting for an account: NguzoPay's (null) or a business's own (D-043). */
    public function rail(string $code, ?ProviderConnection $connection = null): DisbursementRail
    {
        $rail = $this->rails()[$code] ?? throw ValidationException::withMessages(['rail' => "Unknown payout rail \"{$code}\"."]);

        return $rail->forConnection($connection);
    }

    /** @return array{owed: int, reserved: int, available: int, fee: int, min: int} */
    public function balance(Business $business): array
    {
        $owed = max(0, $this->ledger->balance($this->ledger->merchantPayable($business)));
        // Payouts from the business's own provider account never touch what NguzoPay owes it.
        $reserved = (int) Payout::open()->where('business_id', $business->id)->whereNull('provider_connection_id')->sum(DB::raw('amount + fee'));

        return [
            'owed' => $owed,
            'reserved' => $reserved,
            'available' => max(0, $owed - $reserved),
            'fee' => $this->fee($business), // the lowest it can be; the destination decides (feeFor)
            'min' => (int) config('nguzopay.payouts.min_amount'),
        ];
    }

    private function replay(Payout $prior, array $data, User $actor): Payout
    {
        $destination = $this->destination($data);
        if ($prior->requested_by !== $actor->id || (int) $prior->amount !== (int) $data['amount']
            || $prior->kind !== (isset($data['provider']) ? 'direct' : 'withdrawal')
            || (isset($data['provider']) && $prior->connection?->provider !== $data['provider'])
            || collect($destination)->contains(fn ($value, $key) => $prior->{$key} !== $value)) {
            throw ValidationException::withMessages(['idempotency_key' => 'This key already identifies a different payout.']);
        }

        return $prior;
    }

    private function ensureOpen(Business $business, ?int $amount = null): void
    {
        $paused = DB::table('security_controls')->where('name', 'payout_pause')->value('enabled');
        if ($paused === null || $paused || $business->status !== BusinessStatus::Active) {
            throw ValidationException::withMessages(['business' => 'Payouts are unavailable for this business.']);
        }
        if ($amount !== null && ($amount <= 0 || $amount > config('nguzopay.payouts.maximum'))) {
            throw ValidationException::withMessages(['amount' => 'Outside the permitted withdrawal range.']);
        }
    }

    public function request(Business $business, array $data, User $actor): Payout
    {
        if (! empty($data['idempotency_key']) && ($existing = $business->payouts()->where('idempotency_key', $data['idempotency_key'])->first())) {
            return $this->replay($existing, $data, $actor);
        }
        if (! $business->canCollect()) {
            throw ValidationException::withMessages(['business' => 'Withdrawals open once NguzoPay has verified this business.']);
        }

        $destination = $this->destination($data);

        return DB::transaction(function () use ($business, $data, $actor, $destination) {
            // Serialise withdrawals per business so two requests can't both spend the same balance.
            $business = Business::whereKey($business->id)->lockForUpdate()->firstOrFail();
            $this->ensureOpen($business, (int) $data['amount']);
            if (! empty($data['idempotency_key']) && ($prior = $business->payouts()->where('idempotency_key', $data['idempotency_key'])->first())) {
                return $this->replay($prior, $data, $actor);
            }
            $balance = $this->balance($business);
            $balance['fee'] = $this->feeFor($business, $destination);
            $amount = (int) $data['amount'];

            if ($amount < $balance['min']) {
                throw ValidationException::withMessages(['amount' => 'The minimum withdrawal is TZS '.number_format($balance['min']).'.']);
            }
            if ($amount + $balance['fee'] > $balance['available']) {
                throw ValidationException::withMessages(['amount' => 'This is more than your available balance of TZS '.number_format($balance['available']).($balance['fee'] ? ' (including the TZS '.number_format($balance['fee']).' fee)' : '').'.']);
            }

            $payout = $business->payouts()->create($destination + [
                'reference' => $this->reference(),
                'amount' => $amount,
                'fee' => $balance['fee'],
                'narration' => isset($data['narration']) ? mb_substr(trim($data['narration']), 0, 140) : null,
                'status' => 'requested',
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'beneficiary_id' => $data['beneficiary_id'] ?? null,
                'requested_by' => $actor->id,
            ]);

            $this->audit->record('payout.requested', $payout, [
                'reference' => $payout->reference, 'amount' => $amount, 'channel' => $payout->channel, 'account' => $payout->maskedAccount(),
            ], actor: $actor, business: $business);

            return $payout;
        });
    }

    /**
     * Send money from the business's own provider account (D-043): salaries, refunds, suppliers.
     * NguzoPay never holds this money; the provider checks the business's balance. Sent at once
     * (the requester confirmed with the password); the outcome settles from the provider's status.
     * NguzoPay's payout fee for it is billed on the monthly statement.
     */
    public function sendDirect(Business $business, array $data, User $actor, ProviderAccounts $accounts): Payout
    {
        if (! empty($data['idempotency_key']) && ($existing = $business->payouts()->where('idempotency_key', $data['idempotency_key'])->first())) {
            return $this->replay($existing, $data, $actor);
        }

        $this->ensureOpen($business, (int) $data['amount']);
        if ((int) $data['amount'] >= config('nguzopay.payouts.review_at')) {
            throw ValidationException::withMessages(['amount' => 'Direct payouts above the review threshold are disabled.']);
        }
        $code = (string) $data['provider'];
        $connection = $accounts->active($business, $code);
        if (! $connection?->isOwn() || ! $connection->payouts_enabled) {
            throw ValidationException::withMessages(['provider' => 'Turn on payouts for your own account with this provider first.']);
        }

        $destination = $this->destination($data);
        $values = $destination + [
            'kind' => 'direct',
            'reference' => $this->reference(),
            'amount' => (int) $data['amount'],
            'fee' => (int) config('nguzopay.payouts.own_fee_fixed'),
            'narration' => isset($data['narration']) ? mb_substr(trim($data['narration']), 0, 140) : null,
            'status' => 'requested',
            'provider_connection_id' => $connection->id,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'beneficiary_id' => $data['beneficiary_id'] ?? null,
            'requested_by' => $actor->id,
        ];
        $payout = isset($data['idempotency_key'])
            ? $business->payouts()->createOrFirst(['idempotency_key' => $data['idempotency_key']], $values)
            : $business->payouts()->create($values);
        if (! $payout->wasRecentlyCreated) {
            return $this->replay($payout, $data, $actor);
        }
        $this->audit->record('payout.requested', $payout, [
            'reference' => $payout->reference, 'amount' => $payout->amount, 'kind' => 'direct', 'provider' => $code, 'account' => $payout->maskedAccount(),
        ], actor: $actor, business: $business);

        $rail = $this->rail($code, $connection);
        if ($reason = $rail->cannotSend($payout->setRelation('business', $business))) {
            $payout->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 255)])->save();

            throw ValidationException::withMessages(['provider' => $reason]);
        }

        return $this->sendViaRail($payout, $code, $actor);
    }

    /**
     * Where the sweep pays this business. Changing it is the classic fraud target,
     * so it needs 2FA (route) and is audited with the old and new masked account.
     */
    public function setSettlementAccount(Business $business, array $data, User $actor): SettlementAccount
    {
        $d = $this->destination($data);
        $before = $business->settlementAccount;

        $account = SettlementAccount::updateOrCreate(['business_id' => $business->id], [
            'channel' => $d['channel'],
            'operator' => $d['operator'],
            'bank_name' => $d['bank_name'],
            'account_name' => $d['recipient_name'],
            'account_number' => $d['recipient_account'],
            'updated_by' => $actor->id,
        ]);

        $this->audit->record($before ? 'settlement_account.changed' : 'settlement_account.set', $business, array_filter([
            'from' => $before ? $before->masked().' ('.($before->bank_name ?: $before->operator?->label()).')' : null,
            'to' => $account->masked().' ('.($account->bank_name ?: $account->operator?->label()).')',
        ]), actor: $actor);

        return $account;
    }

    /**
     * T+0 sweep (D-016 + D-029): pay a new settlement to the settlement account.
     * The amount is the settlement's net, capped at the available balance, so money
     * the merchant already withdrew by hand is never paid twice.
     * Returns null when there is no account yet (the settlement waits) or nothing left.
     */
    public function sweep(Settlement $settlement): ?Payout
    {
        return DB::transaction(function () use ($settlement) {
            $business = Business::whereKey($settlement->business_id)->lockForUpdate()->firstOrFail();
            if (Payout::where('settlement_id', $settlement->id)->exists()) {
                return Payout::where('settlement_id', $settlement->id)->first();
            }

            $this->ensureOpen($business);
            $account = $business->settlementAccount;
            if (! $account) {
                $this->audit->record('settlement.no_account', $settlement, ['net_amount' => $settlement->net_amount], business: $business);

                return null;
            }

            $amount = min($settlement->net_amount, $this->balance($business)['available']);
            if ($amount <= 0) {
                $settlement->forceFill(['status' => 'covered', 'paid_at' => now()])->save();
                $this->audit->record('settlement.covered', $settlement, ['reason' => 'already withdrawn'], business: $business);

                return null;
            }

            $payout = $business->payouts()->create([
                'kind' => 'settlement',
                'settlement_id' => $settlement->id,
                'reference' => $this->reference(),
                'amount' => $amount,
                'fee' => 0, // NguzoPay's fee was taken from each payment (D-015)
                'channel' => $account->channel,
                'operator' => $account->operator,
                'bank_name' => $account->bank_name,
                'recipient_name' => $account->account_name,
                'recipient_account' => $account->account_number,
                'narration' => 'Settlement '.$settlement->settlement_date->format('j M Y'),
                'status' => 'requested',
            ]);

            $this->audit->record('payout.requested', $payout, [
                'reference' => $payout->reference, 'amount' => $amount, 'kind' => 'settlement', 'settlement' => $settlement->id, 'account' => $payout->maskedAccount(),
            ], business: $business);

            return $payout;
        });
    }

    public function cancel(Payout $payout, User $actor): Payout
    {
        if ($payout->kind === 'settlement') {
            throw ValidationException::withMessages(['status' => 'Settlement payouts are sent automatically and can\'t be cancelled.']);
        }

        return $this->transition($payout, ['requested'], 'cancelled', $actor, 'payout.cancelled');
    }

    /** NGUZO finance has started the transfer. */
    public function markProcessing(Payout $payout, User $admin): Payout
    {
        return $this->transition($payout, ['requested'], 'processing', $admin, 'payout.processing');
    }

    /**
     * The money left: book it (merchant payable down, the source of the money down; fee to revenue).
     * Snippe pays from NguzoPay's Snippe balance (provider_clearing:snippe) and charges its fee there,
     * booked as a payout cost. Other payouts leave the payout float. A null actor is the payout rail.
     */
    public function complete(Payout $payout, string $externalReference, ?User $admin, ?int $railFee = null): Payout
    {
        return DB::transaction(function () use ($payout, $externalReference, $admin, $railFee) {
            $payout = $this->transition($payout, ['requested', 'processing'], 'completed', $admin, 'payout.completed', array_filter([
                'external_reference' => $externalReference,
                'rail_fee' => $railFee,
            ], fn ($v) => $v !== null));

            // Sent from the business's own provider account: none of it was NguzoPay's money.
            // Its NguzoPay fee is billed on the monthly statement (D-043).
            if ($payout->provider_connection_id) {
                if ($payout->fee > 0) {
                    $this->ledger->post('payout.own_fee', $payout, [
                        [$this->ledger->account("fee_receivable:{$payout->business_id}", AccountType::Asset, $payout->business_id), $payout->fee, 0],
                        [$this->ledger->feeRevenue(), 0, $payout->fee],
                    ], "Fee on own-account payout {$payout->reference}");
                }

                return $payout;
            }

            // Rails that pay from NguzoPay's wallet at the provider (Snippe, Selcom): the wallet goes down
            // and the rail's fee is a payout cost. Other rails leave the generic payout float.
            $fromProviderWallet = in_array($payout->rail, ['snippe', 'selcom'], true);
            $cost = $fromProviderWallet ? (int) $payout->rail_fee : 0;

            $this->ledger->post('payout', $payout, [
                [$this->ledger->merchantPayable($payout->business_id), $payout->total(), 0],
                [$this->ledger->account('payout_costs', AccountType::Expense), $cost, 0],
                [$fromProviderWallet ? $this->ledger->providerClearing($payout->rail) : $this->ledger->account('payout_float', AccountType::Asset), 0, $payout->amount + $cost],
                [$this->ledger->feeRevenue(), 0, $payout->fee],
            ], "Payout {$payout->reference}");

            $payout->settlement?->forceFill(['status' => 'paid', 'payout_reference' => $externalReference, 'paid_at' => now()])->save();

            return $payout;
        });
    }

    /** The money stays owed and becomes available to withdraw by hand. */
    public function fail(Payout $payout, string $reason, ?User $admin): Payout
    {
        $payout = $this->transition($payout, ['requested', 'processing'], 'failed', $admin, 'payout.failed', ['failure_reason' => mb_substr($reason, 0, 255)]);
        $payout->settlement?->forceFill(['status' => 'failed'])->save();

        return $payout;
    }

    private function transition(Payout $payout, array $from, string $to, ?User $actor, string $action, array $extra = []): Payout
    {
        return DB::transaction(function () use ($payout, $from, $to, $actor, $action, $extra) {
            $payout = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            // Never obstruct status reconciliation for funds already dispatched.
            if ($actor && in_array($to, ['processing', 'completed'], true)) {
                $this->ensureOpen($payout->business, $payout->amount);
                if ($payout->amount >= config('nguzopay.payouts.review_at')
                    && (! $actor->is_platform_admin || $payout->requested_by === $actor->id)) {
                    throw ValidationException::withMessages(['payout' => 'A different administrator must approve this payout.']);
                }
            }
            if (! in_array($payout->status, $from, true)) {
                throw ValidationException::withMessages(['status' => "This withdrawal is {$payout->status} and can't be changed that way."]);
            }

            $payout->forceFill($extra + ['status' => $to] + ($to === 'cancelled' ? [] : ['processed_by' => $actor?->id ?? $payout->processed_by, 'processed_at' => now()]))->save();
            $this->audit->record($action, $payout, array_filter(['reference' => $payout->reference] + $extra), actor: $actor, business: $payout->business);

            return $payout;
        });
    }

    /** Ask Azampay whose wallet this is, so finance can compare it with the recipient name. */
    public function checkName(Payout $payout, User $admin): Payout
    {
        $bank = $this->disbursement->bankName($payout);
        if (! $bank) {
            throw ValidationException::withMessages(['payout' => 'Azampay looks up Airtel Money, Mixx by Yas and AzamPesa wallets only.']);
        }

        $result = $this->disbursement->nameLookup($bank, $payout->recipient_account);
        $payout->forceFill(['name_check' => $result + ['checked_at' => now()->toIso8601String()]])->save();
        $this->audit->record('payout.name_checked', $payout, ['reference' => $payout->reference, 'found' => $result['name']], actor: $admin, business: $payout->business);

        return $payout;
    }

    /** Finance sends a requested payout through Azampay (kept for the existing route). */
    public function sendViaAzampay(Payout $payout, User $admin): Payout
    {
        return $this->sendViaRail($payout, 'azampay', $admin);
    }

    /**
     * Finance sends a requested payout through a rail (Azampay or Snippe). The payout is locked
     * into "processing" before the call, so it can't be sent twice or paid by hand meanwhile.
     * Refused: back to "requested" with the reason. Otherwise it waits for the outcome, which
     * is only accepted once the rail's status endpoint confirms it.
     */
    public function sendViaRail(Payout $payout, string $code, User $admin): Payout
    {
        $rail = $this->rail($code, $payout->provider_connection_id ? $payout->connection : null);
        if ($reason = $rail->cannotSend($payout->loadMissing('business'))) {
            throw ValidationException::withMessages(['payout' => $reason]);
        }

        $payout = $this->transition($payout, ['requested'], 'processing', $admin, 'payout.rail_sending', ['rail' => $rail->code(), 'rail_state' => 'sending', 'rail_sent_at' => now()]);
        $result = $rail->disburse($payout->loadMissing('business'));

        return DB::transaction(function () use ($payout, $result, $admin, $rail) {
            $payout = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            if (! $result->wentOut() && $payout->kind === 'direct') {
                // Sent by the business itself from its own account: a refusal ends it (nothing to pay by hand).
                $payout->forceFill(['status' => 'failed', 'failure_reason' => mb_substr($result->message, 0, 255), 'rail_state' => null, 'rail_message' => mb_substr($result->message, 0, 255)])->save();
                $this->audit->record('payout.rail_refused', $payout, ['reference' => $payout->reference, 'rail' => $rail->code(), 'message' => $result->message], actor: $admin, business: $payout->business);

                return $payout;
            }
            if (! $result->wentOut()) {
                $payout->forceFill(['status' => 'requested', 'rail' => null, 'rail_state' => null, 'rail_sent_at' => null, 'rail_message' => mb_substr($result->message, 0, 255), 'processed_by' => null, 'processed_at' => null])->save();
                $this->audit->record('payout.rail_refused', $payout, ['reference' => $payout->reference, 'rail' => $rail->code(), 'message' => $result->message], actor: $admin, business: $payout->business);

                return $payout;
            }

            $payout->forceFill([
                'provider_reference' => $payout->provider_reference ?? $result->reference,
                'rail_state' => $result->state,
                'rail_message' => mb_substr($result->message, 0, 255),
            ])->save();
            $this->audit->record('payout.rail_sent', $payout, ['reference' => $payout->reference, 'rail' => $rail->code(), 'state' => $result->state, 'pg_reference' => $result->reference], actor: $admin, business: $payout->business);

            return $payout;
        });
    }

    /**
     * Settle a rail payout from the rail's status endpoint (never from a callback alone).
     * Returns the new status, or null while it is still pending.
     */
    public function confirmFromRail(Payout $payout, ?string $pgReference = null): ?string
    {
        if (! $payout->rail || ! isset($this->rails()[$payout->rail])) {
            return null;
        }
        if ($payout->status === 'completed') {
            $this->checkReversal($payout);

            return null;
        }
        if ($payout->status !== 'processing') {
            return null;
        }
        if ($pgReference && ! $payout->provider_reference) {
            $payout->forceFill(['provider_reference' => mb_substr($pgReference, 0, 128)])->save();
        }

        $rail = $this->rail($payout->rail, $payout->provider_connection_id ? $payout->connection : null);
        $status = $rail->status($payout->loadMissing('business'));

        // An unclear send that the rail has now confirmed receiving.
        if (! empty($status['provider_reference']) && ! $payout->provider_reference) {
            $payout->forceFill(['provider_reference' => mb_substr($status['provider_reference'], 0, 128), 'rail_state' => 'sent'])->save();
        }
        if (! in_array($status['outcome'], ['success', 'failure', 'reversed'], true)) {
            if ($status['message'] && $status['message'] !== $payout->rail_message) {
                $payout->forceFill(['rail_message' => mb_substr($status['message'], 0, 255)])->save();
            }

            return null;
        }

        // The callback and the scheduled check can race: settle under the payout lock, once.
        try {
            return DB::transaction(function () use ($payout, $status, $rail) {
                $locked = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
                if ($locked->status !== 'processing' || $locked->rail !== $rail->code()) {
                    return null; // already settled by the other path, or by finance
                }

                if ($status['outcome'] === 'success') {
                    $this->complete($locked, $status['reference'] ?? $locked->provider_reference, null, $status['fee'] ?? null);

                    return 'completed';
                }

                $this->fail($locked, $rail->label().': '.($status['message'] ?? ($status['outcome'] === 'reversed' ? 'the transfer was reversed.' : 'the transfer failed.')), null);

                return 'failed';
            });
        } catch (ValidationException) {
            return null;
        }
    }

    /**
     * A completed payout the rail later reversed: the merchant's money came back to NguzoPay.
     * Nothing is booked automatically; finance is alerted (audit + error report) to decide.
     */
    private function checkReversal(Payout $payout): void
    {
        if ($payout->rail !== 'snippe' || $payout->rail_state === 'reversed') {
            return;
        }

        $status = $this->rail('snippe', $payout->provider_connection_id ? $payout->connection : null)->status($payout->loadMissing('business'));
        if ($status['outcome'] !== 'reversed') {
            return;
        }

        $payout->forceFill(['rail_state' => 'reversed', 'rail_message' => 'Snippe reversed this payout after it completed. Finance must review it.'])->save();
        $this->audit->record('payout.reversed_by_rail', $payout, ['reference' => $payout->reference, 'rail' => 'snippe', 'amount' => $payout->amount], business: $payout->business);
        report(new \RuntimeException("Snippe reversed completed payout {$payout->reference}; finance must review it."));
    }

    /** @return array<string, mixed> */
    public function destination(array $data): array
    {
        if ($data['channel'] === 'mobile_money') {
            try {
                $phone = PhoneNumber::normalize((string) $data['recipient_account']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['recipient_account' => 'Enter a valid Tanzanian mobile number.']);
            }
            $operator = ! empty($data['operator']) ? MobileOperator::from($data['operator']) : MobileOperator::fromPhone($phone);
            if (! $operator) {
                throw ValidationException::withMessages(['operator' => 'Choose the mobile network.']);
            }

            return ['channel' => 'mobile_money', 'operator' => $operator, 'recipient_account' => $phone, 'recipient_name' => trim($data['recipient_name']), 'bank_name' => null];
        }

        $account = preg_replace('/\s+/', '', (string) $data['recipient_account']);
        if (! preg_match('/^[0-9A-Za-z]{6,30}$/', $account)) {
            throw ValidationException::withMessages(['recipient_account' => 'Enter a valid bank account number.']);
        }

        // Stored by its standard name, so a payout rail can find the bank's code (D-042).
        $bank = TanzanianBanks::codeFor($data['bank_name'] ?? null);
        if (! $bank) {
            throw ValidationException::withMessages(['bank_name' => 'Choose the bank from the list.']);
        }

        return ['channel' => 'bank', 'operator' => null, 'bank_name' => TanzanianBanks::ALL[$bank], 'recipient_account' => $account, 'recipient_name' => trim($data['recipient_name'])];
    }

    /**
     * NguzoPay's fee on a withdrawal from its balance (D-044): the cheapest of the business's
     * NguzoPay-account providers that can pay this destination (Azampay: Airtel, Mixx and AzamPesa
     * wallets; Snippe: those, HaloPesa and banks; Selcom: any). If none can, the cheapest of them.
     * A business on none of them pays PAYOUT_FEE_FIXED.
     */
    public function feeFor(Business $business, ?array $destination = null): int
    {
        $fees = (array) config('nguzopay.payouts.provider_fees');
        $used = array_values(array_filter(array_keys($fees), fn (string $code) => ($c = $this->accounts->active($business, $code)) && ! $c->isOwn()));
        if ($used === []) {
            return (int) config('nguzopay.payouts.fee_fixed');
        }

        $canPay = $destination === null ? $used : array_values(array_filter($used, fn (string $code) => $this->canPay($code, $destination)));

        return (int) min(array_map(fn (string $code) => (int) $fees[$code], $canPay ?: $used));
    }

    private function canPay(string $code, array $d): bool
    {
        $operator = $d['operator'] ?? null;
        $wallet = $operator instanceof MobileOperator ? $operator->value : $operator;

        return match ($code) {
            'azampay' => $d['channel'] === 'mobile_money' && isset(AzampayDisbursement::BANKS[$wallet]),
            'snippe' => $d['channel'] === 'bank' || isset(SnippeDisbursement::NETWORKS[$wallet]),
            // Selcom pays every TZ mobile wallet and TZ banks.
            'selcom' => $d['channel'] === 'bank' || ($d['channel'] === 'mobile_money' && $wallet !== null),
            default => true,
        };
    }

    private function fee(Business $business): int
    {
        return $this->feeFor($business);
    }

    private function reference(): string
    {
        do {
            $ref = 'PO'.strtoupper(Str::random(10));
        } while (Payout::where('reference', $ref)->exists());

        return $ref;
    }
}
