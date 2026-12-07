<?php

namespace App\Domain\Collections\Connections;

use App\Domain\Business\Models\Business;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Vault\VaultEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/**
 * How one business uses one payment provider (D-043): off, NguzoPay's account
 * ("platform"), or its own account with its own keys ("own").
 * No row means NguzoPay's account, when NguzoPay offers that provider.
 */
class ProviderConnection extends Model
{
    use HasUlids;

    public const PLATFORM = 'platform';

    public const OWN = 'own';

    protected $guarded = [];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => VaultEncrypted::class.':json',
            'enabled' => 'boolean',
            'payouts_enabled' => 'boolean',
            'tested_at' => 'datetime',
            'blocked_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /** The NGUZO admin who switched it off (P1-1). */
    public function blocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by');
    }

    public function isOwn(): bool
    {
        return $this->mode === self::OWN;
    }

    /** Usable for new payments: switched on, not blocked by NGUZO, and (own keys) passed the last test. */
    public function isActive(): bool
    {
        return $this->enabled && ! $this->blocked_at && (! $this->isOwn() || $this->status === 'active');
    }

    /** The business's keys as provider settings, laid over the .env settings. */
    public function settings(): array
    {
        if (! $this->isOwn()) {
            return [];
        }

        $values = array_filter((array) $this->credentials, fn ($v) => $v !== null && $v !== '');
        foreach ($values as $key => $value) {
            if (str_ends_with($key, 'checksum_fields') && is_string($value)) {
                $values[$key] = array_values(array_filter(array_map('trim', explode(',', $value))));
            }
        }
        $settings = Arr::undot($values);

        // Payouts from the business's own balance are switched on per connection, not by .env.
        return match ($this->provider) {
            'snippe' => $settings + ['payouts_enabled' => $this->payouts_enabled],
            'azampay' => array_replace_recursive($settings, ['disbursement' => ['enabled' => $this->payouts_enabled]]),
            default => $settings,
        };
    }

    /** Which credential fields are filled (never their values). */
    public function filledFields(): array
    {
        return array_keys(array_filter((array) $this->credentials, fn ($v) => $v !== null && $v !== ''));
    }
}
