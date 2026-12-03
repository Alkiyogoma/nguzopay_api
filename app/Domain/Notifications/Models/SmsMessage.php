<?php

namespace App\Domain\Notifications\Models;

use App\Domain\Business\Models\Business;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** A receipt or invoice SMS sent for a business (D-040). OTPs are never stored here. */
class SmsMessage extends Model
{
    use HasUlids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['segments' => 'integer', 'sent_at' => 'datetime'];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** GSM-7 messages split at 153 characters; anything else (UCS-2) at 67. */
    public static function segments(string $body): int
    {
        $gsm = preg_match('/^[\x{0A}\x{0D}\x{20}-\x{7E}£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€]*$/u', $body) === 1;
        $length = mb_strlen($body);
        [$single, $multi] = $gsm ? [160, 153] : [70, 67];

        return $length <= $single ? 1 : (int) ceil($length / $multi);
    }
}
