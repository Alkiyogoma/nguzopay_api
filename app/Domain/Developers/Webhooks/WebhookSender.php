<?php

namespace App\Domain\Developers\Webhooks;

use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Support\SafeUrl;
use App\Domain\Developers\Support\UnsafeUrl;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one delivery attempt. Any 2xx within the timeout is success. Redirects are not
 * followed, and the connection is pinned to the address SafeUrl checked.
 * Retries: 1 min, 5 min, 30 min, 2 h, 6 h, 12 h, 24 h (8 attempts over about two days).
 * After 10 deliveries in a row fail for good, the endpoint is switched off.
 */
class WebhookSender
{
    public const BACKOFF_SECONDS = [60, 300, 1800, 7200, 21600, 43200, 86400];

    public const DISABLE_AFTER = 10;

    public function __construct(private readonly AuditLogger $audit) {}

    public function attempt(WebhookDelivery $delivery): WebhookDelivery
    {
        $delivery->loadMissing('event', 'endpoint');
        $endpoint = $delivery->endpoint;
        $event = $delivery->event;
        $body = $event->body();
        $timestamp = time();
        $started = microtime(true);
        $status = null;
        $excerpt = null;
        $error = null;

        try {
            if (! $endpoint->enabled) {
                throw new UnsafeUrl('The endpoint is switched off.');
            }
            $target = SafeUrl::check($endpoint->url);

            $request = Http::timeout((int) config('nguzopay.webhooks.timeout', 10))
                ->connectTimeout(5)
                ->withoutRedirecting()
                ->withHeaders([
                    'User-Agent' => 'NguzoPay-Webhooks/1.0',
                    'Content-Type' => 'application/json',
                    'NguzoPay-Event' => $event->type,
                    'NguzoPay-Event-Id' => $event->id,
                    'NguzoPay-Delivery' => $delivery->id,
                    'NguzoPay-Signature' => Signature::header($endpoint->secret, $timestamp, $body),
                ]);
            if ($target['ip']) {
                $request = $request->withOptions(['curl' => [CURLOPT_RESOLVE => ["{$target['host']}:{$target['port']}:{$target['ip']}"]]]);
            }

            $response = $request->withBody($body, 'application/json')->post($endpoint->url);
            $status = $response->status();
            $excerpt = Str::limit(preg_replace('/\s+/', ' ', (string) $response->body()), 480, '…');
            if (! $response->successful()) {
                $error = "HTTP {$status}";
            }
        } catch (UnsafeUrl $e) {
            $error = $e->getMessage();
        } catch (ConnectionException $e) {
            $error = Str::limit('Could not connect: '.$e->getMessage(), 250);
        } catch (Throwable $e) {
            report($e);
            $error = 'Delivery error.';
        }

        $ms = (int) round((microtime(true) - $started) * 1000);

        return DB::transaction(function () use ($delivery, $status, $excerpt, $error, $ms) {
            $delivery = WebhookDelivery::whereKey($delivery->id)->lockForUpdate()->firstOrFail();
            $endpoint = $delivery->endpoint()->lockForUpdate()->firstOrFail();
            $attempts = $delivery->attempts + 1;
            $common = ['attempts' => $attempts, 'last_status_code' => $status, 'response_excerpt' => $excerpt, 'duration_ms' => $ms];

            if ($error === null) {
                $delivery->forceFill($common + ['status' => 'succeeded', 'last_error' => null, 'delivered_at' => now(), 'next_attempt_at' => null])->save();
                $endpoint->forceFill(['consecutive_failures' => 0, 'last_success_at' => now()])->save();

                return $delivery;
            }

            $wait = self::BACKOFF_SECONDS[$attempts - 1] ?? null;
            $delivery->forceFill($common + [
                'status' => $wait === null ? 'failed' : 'pending',
                'last_error' => Str::limit($error, 250),
                'next_attempt_at' => $wait === null ? null : now()->addSeconds($wait),
            ])->save();

            $endpoint->last_failure_at = now();
            if ($wait === null) {
                $endpoint->consecutive_failures++;
                if ($endpoint->enabled && $endpoint->consecutive_failures >= self::DISABLE_AFTER) {
                    $endpoint->enabled = false;
                    $endpoint->disabled_reason = 'Switched off after '.self::DISABLE_AFTER.' failed deliveries in a row.';
                    $this->audit->record('webhook_endpoint.auto_disabled', $endpoint, ['url' => $endpoint->url], business: $endpoint->loadMissing('apiKey.business')->apiKey?->business);
                }
            }
            $endpoint->save();

            return $delivery;
        });
    }
}
