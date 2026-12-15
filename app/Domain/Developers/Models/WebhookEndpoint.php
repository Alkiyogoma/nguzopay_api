<?php

namespace App\Domain\Developers\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Platform\Vault\VaultEncrypted;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The callback URL that receives signed event notifications for one API key (D-038). */
class WebhookEndpoint extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'secret' => VaultEncrypted::class,
            'enabled' => 'boolean',
            'consecutive_failures' => 'integer',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
        ];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }

    /** The business this webhook serves, through its API key. */
    protected function business(): Attribute
    {
        return Attribute::get(fn (): ?Business => $this->apiKey?->business);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function wants(string $type): bool
    {
        $events = $this->events ?? [];

        return $type === 'ping' || in_array('*', $events, true) || in_array($type, $events, true);
    }
}
