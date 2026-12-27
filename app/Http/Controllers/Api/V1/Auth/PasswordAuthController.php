<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\SessionIssuer;
use App\Domain\Platform\Services\AuditLogger;
use App\Domain\Platform\Support\TanzaniaRegions;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class PasswordAuthController extends Controller
{
    public function __construct(
        private readonly SessionIssuer $sessions,
        private readonly AuditLogger $audit,
    ) {}

    public function register(Request $request): JsonResponse
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => Str::lower($request->input('email'))]);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers(), 'not_regex:/^(password|qwerty|letmein|welcome|nguzopay|admin|changeme)[0-9!@#$%._-]*$/i'],
            'password_confirmation' => ['required', 'string'],
            'region' => ['required', 'string', TanzaniaRegions::rule()],
            'device_name' => ['nullable', 'string', 'max:100'],
        ], [
            'name.required' => 'Enter your full name.',
            'email.required' => 'Enter your email address.',
            'password.required' => 'Choose a password.',
            'password_confirmation.required' => 'Type your password again to confirm it.',
            'region.required' => 'Choose the region you are in.',
            'region.in' => 'Choose a region from the list.',
        ]);

        $accepted = response()->json(['message' => 'Check your email to verify a new account. If you already have an account, sign in or reset your password.'], 202);
        if (User::reservedEmail($data['email'])) {
            $this->audit->record('security.reserved_registration');

            return $accepted;
        }

        $user = User::createOrFirst(['email' => $data['email']], [
            'name' => $data['name'],
            'region' => $data['region'],
            'password' => $data['password'],
        ]);

        if (! $user->wasRecentlyCreated) {
            return $accepted;
        }
        event(new Registered($user)); // sends the verification email
        $this->audit->record('auth.registered', $user, ['method' => 'password', 'region' => $user->region], actor: $user);

        return $accepted;
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'trusted_device_token' => ['nullable', 'string', 'max:128'],
        ]);

        $user = User::where('email', Str::lower($data['email']))->first();
        // Always run one bcrypt check, so response time does not reveal whether the email has an account.
        $valid = Hash::check($data['password'], $user?->password ?? self::dummyHash());

        if (! $user || ! $user->password || ! $valid || $user->suspended_at || (! $user->hasVerifiedEmail() && ! $user->hasVerifiedPhone())) {
            $this->audit->record('auth.login_failed', $user, ['method' => 'password', 'identity_hash' => hash_hmac('sha256', Str::lower($data['email']), config('app.key'))], actor: $user);

            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        return $this->sessionResponse($this->sessions->begin(
            $user,
            'password',
            $data['device_name'] ?? null,
            $request,
            $data['trusted_device_token'] ?? null,
        ));
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make(Str::random(32));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['message' => 'Signed out.']);
    }

    public function logoutEverywhere(Request $request): JsonResponse
    {
        $user = $request->user();
        $user->revokeAccess();
        $this->audit->record('auth.logout_all', $user);

        return response()->json(['message' => 'Signed out on every device.']);
    }
}
