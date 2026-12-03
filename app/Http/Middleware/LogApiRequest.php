<?php

namespace App\Http\Middleware;

use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Models\ApiRequestLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Logs every merchant API call for the developer portal (method, path, status, timing,
 * key, error code) and returns a NguzoPay-Request-Id header. Never bodies or secrets.
 */
class LogApiRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $requestId = 'req_'.Str::lower((string) Str::ulid());
        $request->attributes->set('request_id', $requestId);

        $response = $next($request);
        $response->headers->set('NguzoPay-Request-Id', $requestId);

        try {
            /** @var ApiKey|null $key */
            $key = $request->attributes->get('api_key');
            $code = null;
            if ($response->getStatusCode() >= 400 && $response instanceof JsonResponse) {
                $data = $response->getData(true);
                $code = is_array($data) ? ($data['code'] ?? (isset($data['errors']) ? 'validation_failed' : null)) : null;
            }

            ApiRequestLog::create([
                'business_id' => $key?->business_id,
                'api_key_id' => $key?->id,
                'request_id' => $requestId,
                'method' => $request->getMethod(),
                'path' => Str::limit('/'.ltrim($request->path(), '/'), 250, ''),
                'status' => $response->getStatusCode(),
                'error_code' => $code ? Str::limit((string) $code, 40, '') : ($response->getStatusCode() === 429 ? 'rate_limited' : null),
                'signed' => (bool) $request->attributes->get('api_signed', false),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
                'ip' => $request->ip(),
                'idempotency_key' => Str::limit((string) ($request->header('Idempotency-Key') ?? ''), 64, '') ?: null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e); // logging must never break the API
        }

        return $response;
    }
}
