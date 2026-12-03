<?php

namespace App\Domain\Developers\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One merchant API call: method, path, status, timing. Never bodies or keys. */
class ApiRequestLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['signed' => 'boolean', 'status' => 'integer', 'duration_ms' => 'integer', 'created_at' => 'datetime'];
    }

    public function apiKey(): BelongsTo
    {
        return $this->belongsTo(ApiKey::class);
    }
}
