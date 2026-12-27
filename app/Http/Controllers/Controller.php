<?php

namespace App\Http\Controllers;

use App\Domain\Collections\Providers\BankCheckout;
use App\Domain\Identity\Support\PhoneNumber;
use App\Http\Resources\UserResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

abstract class Controller
{
    use AuthorizesRequests;

    /** Validate and normalise a Tanzanian mobile number to 255XXXXXXXXX. */
    protected function phone(Request $request, string $field = 'phone', bool $required = true): ?string
    {
        return $this->normalizePhoneInput($request, $field, $required, false);
    }

    /**
     * Validate and normalise a mobile number that may be TZ (255XXXXXXXXX) or
     * DRC (243XXXXXXXXX). Used on flows that reach GoFreshPay (D-050).
     */
    protected function phoneTzOrDrc(Request $request, string $field = 'phone', bool $required = true): ?string
    {
        return $this->normalizePhoneInput($request, $field, $required, true);
    }

    private function normalizePhoneInput(Request $request, string $field, bool $required, bool $allowDrc): ?string
    {
        $value = $request->input($field);

        if (blank($value)) {
            if ($required) {
                throw ValidationException::withMessages([$field => 'Enter your mobile number.']);
            }

            return null;
        }

        try {
            return $allowDrc
                ? PhoneNumber::normalizeTanzaniaOrDrc((string) $value)
                : PhoneNumber::normalize((string) $value);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    /**
     * The payer's bank account and the one-time code from their bank's USSD menu.
     * The code is read here and goes only into the returned object (never stored or logged).
     */
    protected function bankCheckout(Request $request): BankCheckout
    {
        $request->validate([
            'bank' => ['required', Rule::in(array_keys(BankCheckout::BANKS))],
            'account_number' => ['required', 'string', 'max:40'],
            'otp' => ['required', 'string', 'max:12'],
        ], [
            'bank.required' => 'Choose your bank.',
            'otp.required' => 'Enter the one-time code from your bank.',
        ]);

        $account = preg_replace('/[\s-]/', '', (string) $request->input('account_number'));
        if (! preg_match('/^\d{8,20}$/', $account)) {
            throw ValidationException::withMessages(['account_number' => 'Enter your bank account number (digits only).']);
        }
        $otp = preg_replace('/\s/', '', (string) $request->input('otp'));
        if (! preg_match('/^\d{4,8}$/', $otp)) {
            throw ValidationException::withMessages(['otp' => 'The one-time code is 4 to 8 digits.']);
        }

        return new BankCheckout((string) $request->input('bank'), $account, $otp);
    }

    /** Session payload shared by every sign-in endpoint. */
    protected function sessionResponse(array $result, int $status = 200)
    {
        if (isset($result['two_factor_required'])) {
            return response()->json($result, 202);
        }

        $payload = [
            'token' => $result['token'],
            'token_type' => 'Bearer',
            'expires_at' => $result['expires_at'],
            'user' => new UserResource($result['user']),
        ];
        if (! empty($result['trusted_device_token'])) {
            $payload['trusted_device_token'] = $result['trusted_device_token'];
            $payload['trusted_device_expires_in'] = (int) config('nguzopay.auth.trusted_device_ttl_hours', 24) * 3600;
        }

        return response()->json($payload, $status);
    }
}
