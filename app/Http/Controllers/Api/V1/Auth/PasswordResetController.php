<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class PasswordResetController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /** Always answers the same way, so it cannot be used to find out who has an account. */
    public function forgot(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::sendResetLink(['email' => Str::lower($request->input('email'))]);

        return response()->json(['message' => 'If that email has an account, a reset link is on its way.']);
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(10)->letters()->numbers(), 'not_regex:/^(password|qwerty|letmein|welcome|nguzopay|admin|changeme)[0-9!@#$%._-]*$/i'],
        ]);

        $status = DB::transaction(function () use ($data, $request) {
            User::where('email', Str::lower($data['email']))->lockForUpdate()->first();

            return Password::reset(
                ['email' => Str::lower($data['email']), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
                function (User $user, string $password) {
                    // Clicking the emailed link proves the address, so mark it verified too.
                    $user->forceFill([
                        'password' => $password,
                        'email_verified_at' => $user->email_verified_at ?? now(),
                    ])->save();
                    $user->revokeAccess();
                    $this->audit->record('auth.password_reset', $user, actor: $user);
                },
            );
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This reset link is invalid or has expired.']);
        }

        return response()->json(['message' => 'Your password has been reset. Sign in with the new password.']);
    }
}
