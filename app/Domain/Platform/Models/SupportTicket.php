<?php

namespace App\Domain\Platform\Models;

use App\Domain\Business\Models\Business;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupportTicket extends Model
{
    use HasUlids;

    public const CATEGORIES = ['account', 'payments', 'payouts', 'kyc', 'billing', 'api', 'other'];

    protected $guarded = [];

    protected $attributes = ['status' => 'open', 'priority' => 'normal'];

    protected function casts(): array
    {
        return [
            'answered_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function toPortal(): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'category' => $this->category,
            'subject' => $this->subject,
            'message' => $this->message,
            'reply_email' => $this->reply_email,
            'reply_phone' => $this->reply_phone,
            'status' => $this->status,
            'priority' => $this->priority,
            'reply' => $this->reply,
            'answered_at' => $this->answered_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'business' => $this->relationLoaded('business') && $this->business ? ['id' => $this->business->id, 'name' => $this->business->displayName(), 'code' => $this->business->code] : null,
        ];
    }
}
