<?php

namespace App\Domain\Developers\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One thing that happened in a business, as sent to its webhook endpoints. Immutable. */
class WebhookEvent extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** The exact JSON body every endpoint receives for this event. */
    public function body(): string
    {
        return json_encode([
            'id' => $this->id,
            'type' => $this->type,
            'created_at' => $this->created_at->toIso8601String(),
            'business_id' => $this->business_id,
            'data' => $this->payload,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
