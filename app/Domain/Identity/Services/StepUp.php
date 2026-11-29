<?php

namespace App\Domain\Identity\Services;

use App\Domain\Identity\Enums\OtpPurpose;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Step-up confirmation for actions that move money or change how someone signs in
 * (D-035). A stolen session token alone is not enough: the request must also carry
 * the user's password, or, for accounts without one, a fresh SMS code sent to the
 * verified phone (POST /me/step-up/code).
 *
 * Wrong answers are counted per user; after a few the user waits before trying again.
 */
class StepUp
{
    public const PASSWORD_FIELD = 'confirm_password';

    public const CODE_FIELD = 'confirm_code';

    public function __construct(
        private readonly OtpService $otp,
        private readonly AuditLogger $audit,
    ) {}

    /** How this user confirms: "password", "sms" or null (no second factor to ask for). */
    public function method(User $user): ?string
    {
        return match (true) {
            $user->hasPassword() => 'password',
            $user->hasVerifiedPhone() => 'sms',
            default => null,
        };
    }

    /** @return array{phone_hint: string, expires_in: int} */
    public function sendCode(User $user, ?string $ip = null): array
    {
        if (! $user->hasVerifiedPhone()) {
            throw ValidationException::withMessages([self::CODE_FIELD => 'Verify a phone number first. Codes are sent there by SMS.']);
        }

        $this->otp->send($user->phone, OtpPurpose::StepUp, $user, $ip);

        return [
            'phone_hint' => PhoneNumber::mask($user->phone),
            'expires_in' => (int) config('nguzopay.otp.ttl_minutes') * 60,
        ];
    }

    /**
     * Throws a 422 (field confirm_password or confirm_code) unless the request proves
     * the user is present. Users with neither a password nor a verified phone (social
     * sign-in only) have no second factor to ask for and pass through; such users
     * cannot turn on two-step verification, so they never reach money endpoints.
     *
     * @throws ValidationException
     */
    public function confirm(Request $request, User $user, string $action): void
    {
        $method = $this->method($user);
        if ($method === null) {
            return;
        }

        $field = $method === 'password' ? self::PASSWORD_FIELD : self::CODE_FIELD;
        $given = trim((string) $request->input($field));
        $limiterKey = 'step-up:'.$user->getKey();
        $maxAttempts = (int) config('nguzopay.auth.step_up_max_attempts', 5);

        if (RateLimiter::tooManyAttempts($limiterKey, $maxAttempts)) {
            $minutes = (int) ceil(RateLimiter::availableIn($limiterKey) / 60);

            throw new HttpResponseException(response()->json([
                'message' => "Too many wrong confirmations. Try again in {$minutes} minute".($minutes === 1 ? '' : 's').'.',
                'code' => 'step_up_locked',
            ], 429));
        }

        if ($given === '') {
            throw ValidationException::withMessages([$field => $method === 'password'
                ? 'Enter your password to confirm.'
                : 'Enter the code we sent to your phone to confirm.']);
        }

        $ok = $method === 'password'
            ? Hash::check($given, (string) $user->password)
            : $this->codeMatches($user, $given);

        if (! $ok) {
            RateLimiter::hit($limiterKey, (int) config('nguzopay.auth.step_up_decay_minutes', 15) * 60);
            $this->audit->record('auth.step_up_failed', $user, ['action' => $action, 'method' => $method]);

            throw ValidationException::withMessages([$field => $method === 'password'
                ? 'Your password is incorrect.'
                : 'This code is incorrect or has expired.']);
        }

        RateLimiter::clear($limiterKey);
        $this->audit->record('auth.step_up', $user, ['action' => $action, 'method' => $method]);
    }

    private function codeMatches(User $user, string $code): bool
    {
        try {
            $otp = $this->otp->verify($user->phone, OtpPurpose::StepUp, $code, self::CODE_FIELD);
        } catch (ValidationException) {
            return false;
        }

        return $otp->user_id === $user->getKey();
    }
}
