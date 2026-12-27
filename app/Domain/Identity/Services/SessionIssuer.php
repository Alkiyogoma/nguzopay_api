<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\OtpPurpose;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The last step of every sign-in method. Either issues a portal token, or,
 * when the user has 2FA on, sends an SMS code and returns a challenge.
 */
class SessionIssuer
{
    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
        private readonly TrustedDeviceService $trustedDevices,
    ) {}

    /**
     * @return array{two_factor_required: true, challenge: string, phone_hint: string}
     *                                                                                 |array{token: string, expires_at: string, user: User, trusted_device_token?: string}
     */
    public function begin(User $user, string $method, ?string $deviceName = null, ?Request $request = null, ?string $trustedDeviceToken = null): array
    {
        abort_if($user->suspended_at, 403);
        if ($user->two_factor_enabled && ! $user->hasVerifiedPhone()) {
            // Fail closed: never let a missing phone quietly turn two-step sign-in into one step.
            $this->audit->record('auth.two_factor_unavailable', $user, ['method' => $method], actor: $user);

            throw ValidationException::withMessages(['email' => 'Two-step verification is on, but this account has no verified phone. Contact NguzoPay support.']);
        }

        // Trusted device skips the SMS second step (not the password or OAuth itself).
        if (! $user->is_platform_admin && $user->two_factor_enabled && $this->trustedDevices->isTrusted($user, $trustedDeviceToken)) {
            $this->audit->record('auth.two_factor_skipped_trusted_device', $user, ['method' => $method], actor: $user);

            return $this->issue($user, $method.'+trusted', $deviceName);
        }

        if ($user->two_factor_enabled) {
            $challenge = Str::random(48);

            Cache::put(
                $this->challengeKey($challenge),
                ['user_id' => $user->getKey(), 'version' => (int) $user->session_version, 'method' => $method, 'device' => $deviceName],
                now()->addMinutes((int) config('nguzopay.auth.two_factor_challenge_ttl_minutes')),
            );

            $this->otp->send($user->phone, OtpPurpose::TwoFactor, $user, $request?->ip());
            $this->audit->record('auth.two_factor_challenged', $user, ['method' => $method], actor: $user);

            return [
                'two_factor_required' => true,
                'challenge' => $challenge,
                'phone_hint' => PhoneNumber::mask($user->phone),
            ];
        }

        return $this->issue($user, $method, $deviceName);
    }

    /**
     * Send a fresh SMS code for a pending challenge. The new code cancels the earlier one;
     * the challenge itself (and its expiry) stays the same.
     *
     * @return array{phone_hint: string}
     */
    public function resendTwoFactor(string $challenge, ?string $ip = null): array
    {
        $pending = Cache::get($this->challengeKey($challenge));
        $user = $pending ? User::find($pending['user_id']) : null;

        if (! $user || $user->suspended_at || ! $user->two_factor_enabled || ($pending['version'] ?? null) !== (int) $user->session_version || ! $user->hasVerifiedPhone()) {
            throw ValidationException::withMessages(['challenge' => 'This sign-in attempt has expired. Sign in again.']);
        }

        $this->otp->send($user->phone, OtpPurpose::TwoFactor, $user, $ip);
        $this->audit->record('auth.two_factor_resent', $user, ['method' => $pending['method']], actor: $user);

        return ['phone_hint' => PhoneNumber::mask($user->phone)];
    }

    /** @return array{token: string, expires_at: string, user: User, trusted_device_token: string} */
    public function completeTwoFactor(string $challenge, string $code, ?Request $request = null): array
    {
        $key = $this->challengeKey($challenge);
        $pending = Cache::get($key);
        $user = $pending ? User::find($pending['user_id']) : null;

        if (! $user || $user->suspended_at || ! $user->two_factor_enabled || ($pending['version'] ?? null) !== (int) $user->session_version || ! $user->hasVerifiedPhone()) {
            throw ValidationException::withMessages(['challenge' => 'This sign-in attempt has expired. Sign in again.']);
        }

        $otp = $this->otp->verify($user->phone, OtpPurpose::TwoFactor, $code);
        abort_unless($otp->user_id === $user->id, 403);
        Cache::forget($key);

        $session = $this->issue($user, $pending['method'].'+sms', $pending['device']);
        $session['trusted_device_token'] = $this->trustedDevices->issue($user, $request, $pending['device']);

        return $session;
    }

    /** @return array{token: string, expires_at: string, user: User} */
    public function issue(User $user, string $method, ?string $deviceName = null): array
    {
        return DB::transaction(function () use ($user, $method, $deviceName) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->suspended_at || (int) $locked->session_version !== (int) $user->session_version, 403);
            $abilities = str_ends_with($method, '+sms') ? ['portal', 'mfa'] : ['portal'];
            $expiresAt = now()->addMinutes(min(60, (int) config('nguzopay.auth.token_ttl_minutes')));
            $token = $user->createToken(Str::limit($deviceName ?: 'portal', 100, ''), $abilities, $expiresAt);

            $user->forceFill(['last_login_at' => now()])->save();
            $this->audit->record('auth.login', $user, ['method' => $method], actor: $user);

            return [
                'token' => $token->plainTextToken,
                'expires_at' => $expiresAt->toIso8601String(),
                'user' => $user,
            ];
        });
    }

    private function challengeKey(string $challenge): string
    {
        return 'auth:2fa:'.hash('sha256', $challenge);
    }
}
