<?php

namespace App\Domain\Collections\Connections;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Notifications\ProviderAccessChanged;
use App\Domain\Collections\Providers\ProviderRegistry;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Which providers a business uses, and with whose account (D-043).
 *  - off:      the business switched it off
 *  - platform: NguzoPay's account; NguzoPay holds the money and takes its fee from each payment
 *  - own:      the business's own account and keys; money goes straight to the business,
 *              and NguzoPay's fee is billed monthly
 * A business with no choice saved uses NguzoPay's account for every provider NguzoPay offers.
 */
class ProviderAccounts
{
    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly AuditLogger $audit,
    ) {}

    /** NguzoPay itself offers this provider (keys in .env and switched on). */
    public function platformOffers(string $code): bool
    {
        return match ($code) {
            'crdb' => filled(config('nguzopay.payments.crdb.institution_id')),
            'nmb' => filled(config('nguzopay.payments.nmb.bearer_token')),
            default => $this->providers->isEnabled($code),
        };
    }

    /** Providers this deployment shows at all. */
    public function catalog(): array
    {
        return array_filter(ProviderCatalog::ALL, fn ($p, $code) => $code !== 'mock' || $this->providers->knows('mock') && $this->platformOffers('mock'), ARRAY_FILTER_USE_BOTH);
    }

    /** @return Collection<string, ProviderConnection> saved choices, keyed by provider */
    public function saved(Business $business): Collection
    {
        return ProviderConnection::where('business_id', $business->id)->get()->keyBy('provider');
    }

    /**
     * The account to use for new payments with this provider, or null when the business
     * can't use it (switched off, blocked, keys failing, or NguzoPay doesn't offer it).
     * For NguzoPay's account with no saved row, an unsaved "platform" connection is returned.
     */
    public function active(Business $business, string $code, ?Collection $saved = null): ?ProviderConnection
    {
        $row = ($saved ?? $this->saved($business))->get($code);

        if ($row) {
            if (! $row->isActive()) {
                return null;
            }

            return $row->isOwn() ? $row : ($this->platformOffers($code) ? $row : null);
        }

        return $this->platformOffers($code)
            ? new ProviderConnection(['business_id' => $business->id, 'provider' => $code, 'mode' => ProviderConnection::PLATFORM, 'enabled' => true])
            : null;
    }

    /** @return list<string> mobile-money providers this business can send a prompt with */
    public function mobileMoney(Business $business): array
    {
        $saved = $this->saved($business);

        return array_values(array_filter(ProviderCatalog::MOBILE, fn ($code) => $this->providers->knows($code) && $this->active($business, $code, $saved) !== null));
    }

    /** The provider a payment request uses when none is named. */
    public function defaultFor(Business $business): ?string
    {
        $available = $this->mobileMoney($business);
        $preferred = (string) config('nguzopay.payments.default_provider');

        return in_array($preferred, $available, true) ? $preferred : ($available[0] ?? null);
    }

    public function uses(Business $business, string $code): bool
    {
        return $this->active($business, $code) !== null;
    }

    /**
     * The portal's view: one row per provider. Never includes secret values.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(Business $business): array
    {
        $saved = $this->saved($business);
        $rows = [];

        foreach ($this->catalog() as $code => $meta) {
            $row = $saved->get($code);
            $offered = $this->platformOffers($code);
            $mode = $row ? ($row->enabled ? $row->mode : 'off') : ($offered ? ProviderConnection::PLATFORM : 'off');
            $own = $row?->isOwn() ? $row : null;

            $rows[] = [
                'code' => $code,
                'name' => $meta['name'],
                'kind' => $meta['kind'],
                'summary' => $meta['summary'],
                'mode' => $mode,
                'active' => $this->active($business, $code, $saved) !== null,
                'nguzopay_available' => $offered,
                'own_available' => $meta['own'],
                'payouts_available' => $meta['payouts'],
                'status' => $own ? $own->status : null,
                'message' => $row?->blocked_at ? 'Switched off by NguzoPay: '.$row->blocked_reason : ($own?->status === 'failed' ? $own->test_message : null),
                'blocked' => (bool) $row?->blocked_at,
                'blocked_at' => $row?->blocked_at?->toIso8601String(),
                'blocked_reason' => $row?->blocked_reason,
                'tested_at' => $own?->tested_at?->toIso8601String(),
                'payouts_enabled' => (bool) $own?->payouts_enabled,
                'fields' => array_map(fn ($f) => $f + ['filled' => $own ? in_array($f['key'], $own->filledFields(), true) : false, 'value' => ! $f['secret'] && $own ? ($own->credentials[$f['key']] ?? null) : null], $meta['fields']),
                'webhook_url' => $own ? $this->webhookUrl($own) : null,
                'payout_webhook_url' => $own && $code === 'snippe' ? $this->webhookUrl($own, 'snippe-payouts') : null,
            ];
        }

        return $rows;
    }

    /**
     * Save the business's choice for one provider. Own keys are tested before they go live;
     * secrets left blank keep the saved ones.
     *
     * @param  array{mode: string, credentials?: array<string, ?string>, payouts_enabled?: bool}  $data
     */
    public function save(Business $business, string $code, array $data, User $actor): ProviderConnection
    {
        $meta = ProviderCatalog::get($code) ?? throw ValidationException::withMessages(['provider' => 'Unknown provider.']);
        $mode = $data['mode'];

        if ($mode === ProviderConnection::OWN && ! $meta['own']) {
            throw ValidationException::withMessages(['mode' => "{$meta['name']} is only available through NguzoPay."]);
        }
        if ($mode === ProviderConnection::PLATFORM && ! $this->platformOffers($code)) {
            throw ValidationException::withMessages(['mode' => "NguzoPay does not offer {$meta['name']} yet. Use your own account."]);
        }

        return DB::transaction(function () use ($business, $code, $data, $actor, $meta, $mode) {
            $row = ProviderConnection::where('business_id', $business->id)->where('provider', $code)->lockForUpdate()->first();
            if ($row?->blocked_at && $mode !== 'off') {
                throw ValidationException::withMessages(['mode' => 'NguzoPay switched this provider off for your business. Contact support.']);
            }

            $row ??= new ProviderConnection(['business_id' => $business->id, 'provider' => $code]);
            if (! $row->exists) {
                $row->id = $row->newUniqueId(); // the vault binds the keys to the row id
            }
            $before = $row->exists ? ($row->enabled ? $row->mode : 'off') : 'platform';

            $row->enabled = $mode !== 'off';
            $row->updated_by = $actor->id;

            if ($mode === ProviderConnection::OWN) {
                $row->mode = ProviderConnection::OWN;
                $row->credentials = $this->mergeCredentials($code, $row, (array) ($data['credentials'] ?? []));
                $row->webhook_token ??= Str::lower(Str::random(40));
                $row->payouts_enabled = $meta['payouts'] && (bool) ($data['payouts_enabled'] ?? $row->payouts_enabled);
                $this->test($row);
            } elseif ($mode === ProviderConnection::PLATFORM) {
                $row->mode = ProviderConnection::PLATFORM;
                $row->status = 'active';
                $row->payouts_enabled = false;
            }

            $row->save();

            $this->audit->record('provider.changed', $business, array_filter([
                'provider' => $code,
                'from' => $before,
                'to' => $mode,
                'test' => $mode === ProviderConnection::OWN ? ($row->status === 'active' ? 'passed' : 'failed') : null,
                'payouts' => $mode === ProviderConnection::OWN ? $row->payouts_enabled : null,
            ], fn ($v) => $v !== null), actor: $actor);

            return $row;
        });
    }

    /** Check own keys against the provider. Sets status and message; does not save. */
    public function test(ProviderConnection $row): void
    {
        $missing = array_filter(ProviderCatalog::requiredKeys($row->provider), fn ($k) => blank($row->credentials[$k] ?? null));
        $problem = $missing
            ? 'Enter '.implode(', ', array_map(fn ($k) => collect(ProviderCatalog::get($row->provider)['fields'])->firstWhere('key', $k)['label'], $missing)).'.'
            : $this->providers->for($row->provider, $row)->checkCredentials();

        $row->status = $problem ? 'failed' : 'active';
        $row->test_message = $problem ? mb_substr($problem, 0, 255) : null;
        $row->tested_at = now();
    }

    /**
     * NGUZO operations switch a provider off for one business (P1-1). New payments, control
     * numbers and payouts through it are refused; money already received is untouched. The
     * business's own choice is kept, so switching back on restores it.
     */
    public function block(Business $business, string $code, string $reason, User $admin): ProviderConnection
    {
        $row = DB::transaction(function () use ($business, $code, $reason, $admin) {
            $row = ProviderConnection::where('business_id', $business->id)->where('provider', $code)->lockForUpdate()->first()
                ?? new ProviderConnection(['business_id' => $business->id, 'provider' => $code, 'mode' => ProviderConnection::PLATFORM, 'enabled' => true]);
            if ($row->blocked_at) {
                throw ValidationException::withMessages(['provider' => 'This provider is already switched off for this business.']);
            }
            if (! $row->exists) {
                $row->id = $row->newUniqueId();
            }

            $row->forceFill(['blocked_at' => now(), 'blocked_reason' => mb_substr(trim($reason), 0, 255), 'blocked_by' => $admin->id, 'updated_by' => $admin->id])->save();
            $this->audit->record('provider.blocked', $business, ['provider' => $code, 'reason' => $row->blocked_reason], actor: $admin);

            return $row;
        });

        $this->notifyBusiness($business, new ProviderAccessChanged($business->id, $code, true, $row->blocked_reason));

        return $row;
    }

    /** Switch a provider back on for a business. The note is kept in the audit log. */
    public function unblock(Business $business, string $code, ?string $note, User $admin): ProviderConnection
    {
        $row = DB::transaction(function () use ($business, $code, $note, $admin) {
            $row = ProviderConnection::where('business_id', $business->id)->where('provider', $code)->lockForUpdate()->first();
            if (! $row?->blocked_at) {
                throw ValidationException::withMessages(['provider' => 'This provider is not switched off for this business.']);
            }

            $was = ['reason' => $row->blocked_reason, 'since' => $row->blocked_at->toIso8601String()];
            $row->forceFill(['blocked_at' => null, 'blocked_reason' => null, 'blocked_by' => null, 'updated_by' => $admin->id])->save();
            $this->audit->record('provider.unblocked', $business, array_filter(['provider' => $code, 'note' => $note ? mb_substr(trim($note), 0, 255) : null, 'was_reason' => $was['reason'], 'blocked_since' => $was['since']]), actor: $admin);

            return $row;
        });

        $this->notifyBusiness($business, new ProviderAccessChanged($business->id, $code, false));

        return $row;
    }

    /** Email the owner and the business's own address (once if they are the same). */
    private function notifyBusiness(Business $business, ProviderAccessChanged $notification): void
    {
        $business->loadMissing('owner.user');
        $owner = $business->owner?->user;
        $owner?->notify($notification);
        if ($business->email && strcasecmp($business->email, (string) $owner?->email) !== 0) {
            Notification::route('mail', $business->email)->notify($notification);
        }
    }

    public function webhookUrl(ProviderConnection $row, ?string $path = null): string
    {
        return rtrim((string) config('nguzopay.payments.webhook_base_url'), '/').'/api/v1/webhooks/'.($path ?? $row->provider).'/'.$row->webhook_token;
    }

    /** New values replace old ones; a blank secret keeps the saved secret. */
    private function mergeCredentials(string $code, ProviderConnection $row, array $input): array
    {
        $current = $row->exists && $row->credentials ? (array) $row->credentials : [];
        $secrets = ProviderCatalog::secretKeys($code);
        $merged = [];

        foreach (ProviderCatalog::fieldKeys($code) as $key) {
            $value = array_key_exists($key, $input) ? trim((string) $input[$key]) : null;
            $merged[$key] = ($value === null || ($value === '' && in_array($key, $secrets, true))) ? ($current[$key] ?? null) : ($value === '' ? null : $value);
        }

        return $merged;
    }
}
