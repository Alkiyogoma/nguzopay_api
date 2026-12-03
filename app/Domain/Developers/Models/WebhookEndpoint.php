<?php

namespace App\Domain\Developers\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Platform\Vault\VaultEncrypted;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A merchant URL that receives signed event notifications (D-038). */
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

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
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
