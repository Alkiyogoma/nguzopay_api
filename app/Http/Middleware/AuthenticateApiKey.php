<?php

namespace App\Http\Middleware;

use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Services\ApiKeyService;
use App\Domain\Developers\Webhooks\Signature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Merchant API: "Authorization: Bearer np_sk_…". The key decides the business;
 * each route names the scope it needs (api.key:payments:write).
 *
 * Signed requests (D-039): with the key's signing secret, send
 *   NguzoPay-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256(signing secret, "<t>.<METHOD>.<path?query>.<body>")>
 * A signature, when sent, is always checked; a key with require_signature refuses unsigned calls.
 * Each signature is accepted once (replay protection) within the five-minute window.
 */
class AuthenticateApiKey
{
    public function __construct(private readonly ApiKeyService $keys) {}

    public function handle(Request $request, Closure $next, string $scope): Response
    {
        $key = $this->keys->resolve((string) $request->bearerToken());

        if (! $key) {
            return $this->deny(401, 'Invalid, expired or revoked API key.', 'invalid_api_key');
        }
        $request->attributes->set('api_key', $key);

        $signature = (string) $request->header('NguzoPay-Signature', '');
        if ($signature !== '' || $key->require_signature) {
            if ($error = $this->checkSignature($request, $key, $signature)) {
                return $this->deny(401, $error[0], $error[1]);
            }
            $request->attributes->set('api_signed', true);
        }

        if (! $key->allows($scope)) {
            return $this->deny(403, "This API key does not have the {$scope} scope.", 'missing_scope');
        }
        if ($key->business->status->value === 'suspended') {
            return $this->deny(403, 'This business is suspended.', 'business_suspended');
        }

        // At most one write a minute per key, so busy integrations don't hammer the table.
        if (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute())) {
            $key->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->saveQuietly();
        }

        $request->attributes->set('business', $key->business);

        return $next($request);
    }

    /** @return array{0: string, 1: string}|null */
    private function checkSignature(Request $request, ApiKey $key, string $header): ?array
    {
        if ($header === '') {
            return ['This API key only accepts signed requests. Send the NguzoPay-Signature header.', 'signature_required'];
        }
        $secret = $key->signing_secret;
        if (! $secret) {
            return ['This API key has no signing secret. Create one in the portal.', 'signature_invalid'];
        }

        $payload = strtoupper($request->getMethod()).'.'.$request->getRequestUri().'.'.$request->getContent();
        if (! Signature::verify($secret, $header, $payload)) {
            $t = Signature::parse($header)['t'];

            return $t !== null && abs(time() - $t) > Signature::TOLERANCE_SECONDS
                ? ['The signature timestamp is more than five minutes from our clock.', 'signature_expired']
                : ['The request signature does not match.', 'signature_invalid'];
        }

        if (! Cache::add('api-sig:'.$key->id.':'.hash('sha256', $header), 1, Signature::TOLERANCE_SECONDS * 2)) {
            return ['This signed request was already used. Sign each request afresh.', 'signature_replayed'];
        }

        return null;
    }

    private function deny(int $status, string $message, string $code): Response
    {
        return response()->json(['message' => $message, 'code' => $code], $status);
    }
}
