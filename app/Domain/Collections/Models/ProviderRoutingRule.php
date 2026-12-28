<?php

namespace App\Domain\Collections\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProviderRoutingRule extends Model
{
    use HasUlids;

    protected $fillable = [
        'business_id', 'channel', 'operator', 'min_amount', 'max_amount',
        'provider', 'priority', 'enabled', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'operator' => MobileOperator::class,
            'min_amount' => 'integer',
            'max_amount' => 'integer',
            'priority' => 'integer',
            'enabled' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Does this rule match the given request shape? */
    public function matches(?string $channel, ?MobileOperator $operator, int $amount): bool
    {
        if ($this->channel !== null && $this->channel !== $channel) {
            return false;
        }
        if ($this->operator !== null && $this->operator !== $operator) {
            return false;
        }
        if ($this->min_amount !== null && $amount < $this->min_amount) {
            return false;
        }
        if ($this->max_amount !== null && $amount > $this->max_amount) {
            return false;
        }

        return true;
    }
}
