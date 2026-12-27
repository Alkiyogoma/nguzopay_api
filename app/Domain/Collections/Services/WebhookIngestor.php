<?php

namespace App\Domain\Collections\Services;

use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Jobs\ProcessInboundEvent;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Providers\InvalidNotification;
use App\Domain\Collections\Providers\ProviderRegistry;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Provider webhook intake: verify, store, de-duplicate, acknowledge, then
 * process on the queue. Rejected events are kept without a de-duplication key,
 * so a forged copy can never block the genuine event.
 */
class WebhookIngestor
{
    private const REDACT = ['password', 'user', 'clientSecret', 'client_secret'];

    public function __construct(private readonly ProviderRegistry $providers) {}

    /** @return array{status: string, http: int} */
    public function ingest(string $provider, Request $request, ?ProviderConnection $connection = null): array
    {
        // A business's own account has its own URL and its own webhook secret (D-043).
        $adapter = $this->providers->for($provider, $connection);
        $connectionId = $connection?->id;
        if (strlen($request->getContent()) > 262144) {
            return ['status' => 'rejected', 'http' => 413];
        }
        $body = json_decode($request->getContent(), true);
        if ($request->isJson() && (! is_array($body) || array_is_list($body))) {
            return ['status' => 'rejected', 'http' => 400];
        }
        $payload = Arr::except(is_array($body) ? $body : $request->request->all(), self::REDACT);

        try {
            $notification = $adapter->parseNotification($request);
            if (trim($notification->eventKey) === '' || mb_strlen($notification->eventKey) > 190) {
                throw new InvalidNotification('Invalid event reference.');
            }
        } catch (InvalidNotification $e) {
            InboundEvent::create([
                'provider' => $provider,
                'provider_connection_id' => $connectionId,
                'event_key' => null,
                'signature_ok' => false,
                'payload' => $payload,
                'status' => 'rejected',
                'error' => mb_substr($e->getMessage(), 0, 255),
                'ip_address' => $request->ip(),
            ]);

            return ['status' => 'rejected', 'http' => 401];
        }

        try {
            // Own transaction (a savepoint when nested): on PostgreSQL a failed insert would
            // otherwise abort any surrounding transaction, not just this statement.
            $event = DB::transaction(fn () => InboundEvent::create([
                'provider' => $provider,
                'provider_connection_id' => $connectionId,
                'event_key' => mb_substr($notification->eventKey, 0, 190),
                'event_type' => $notification->eventType,
                'signature_ok' => true,
                'payload' => $payload,
                'ip_address' => $request->ip(),
            ]));
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'duplicate', 'http' => 200];
        }

        ProcessInboundEvent::dispatch($event->id, $notification);

        return ['status' => 'accepted', 'http' => 200];
    }
}
