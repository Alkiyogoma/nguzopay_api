<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Models\TrustedDevice;
use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Lets a device that just passed an OTP skip the next one, until trusted_until expires.
 *
 * The plaintext token is returned once, right after a successful OTP, and only its sha256 hash
 * is stored. The portal keeps the token (e.g. HttpOnly cookie) and sends it back on later logins.
 */
class TrustedDeviceService
{
    /** Create a fresh trusted-device record and return the plaintext token (shown once). */
    public function issue(User $user, ?Request $request = null, ?string $label = null): string
    {
        if ($this->ttlHours() <= 0) {
            return '';
        }
        $token = Str::random(64);

        TrustedDevice::create([
            'user_id' => $user->getKey(),
            'token_hash' => $this->hash($token),
            'label' => $label ? Str::limit($label, 100, '') : null,
            'ip' => $request?->ip(),
            'user_agent_hash' => $request && $request->userAgent()
                ? hash('sha256', (string) $request->userAgent())
                : null,
            'trusted_until' => now()->addHours($this->ttlHours()),
            'last_seen_at' => now(),
        ]);

        return $token;
    }

    /** True if the token names an active trusted device for this user. Touches last_seen_at. */
    public function isTrusted(User $user, ?string $token): bool
    {
        if (! $token) {
            return false;
        }

        $device = TrustedDevice::query()
            ->where('user_id', $user->getKey())
            ->where('token_hash', $this->hash($token))
            ->whereNull('revoked_at')
            ->where('trusted_until', '>', now())
            ->first();

        if (! $device) {
            return false;
        }

        $device->forceFill(['last_seen_at' => now()])->save();

        return true;
    }

    /** Revoke every trusted device for a user. Called on password reset, 2FA toggle, sign-out-all. */
    public function revokeAll(User $user): void
    {
        TrustedDevice::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private function ttlHours(): int
    {
        return (int) config('nguzopay.auth.trusted_device_ttl_hours', 24);
    }
}
