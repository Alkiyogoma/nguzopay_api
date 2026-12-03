<?php

namespace App\Domain\Developers\Webhooks;

use App\Domain\Developers\Jobs\DeliverWebhook;
use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Models\WebhookEndpoint;
use App\Domain\Developers\Models\WebhookEvent;

/**
 * Records an event and queues one delivery per subscribed endpoint. Safe inside a
 * transaction: the rows roll back with it, and deliveries go out only after commit.
 */
class WebhookDispatcher
{
    public function emit(string $businessId, string $type, array $payload): ?WebhookEvent
    {
        $endpoints = WebhookEndpoint::where('business_id', $businessId)->where('enabled', true)->get()
            ->filter(fn (WebhookEndpoint $e) => $e->wants($type));

        if ($endpoints->isEmpty()) {
            return null;
        }

        return $this->record($businessId, $type, $payload, $endpoints->all());
    }

    /** A "ping" to one endpoint, from the portal's "Send test event". The caller sends it at once. */
    public function ping(WebhookEndpoint $endpoint): WebhookDelivery
    {
        $event = $this->record($endpoint->business_id, 'ping', [
            'object' => 'ping',
            'message' => 'Test event from the NguzoPay portal.',
            'endpoint_id' => $endpoint->id,
        ], [$endpoint], queue: false);

        return $event->deliveries()->firstOrFail();
    }

    /** @param list<WebhookEndpoint> $endpoints */
    private function record(string $businessId, string $type, array $payload, array $endpoints, bool $queue = true): WebhookEvent
    {
        $event = WebhookEvent::create(['business_id' => $businessId, 'type' => $type, 'payload' => $payload, 'created_at' => now()]);

        foreach ($endpoints as $endpoint) {
            $delivery = $event->deliveries()->create([
                'webhook_endpoint_id' => $endpoint->id,
                'status' => 'pending',
                'next_attempt_at' => now(),
            ]);
            if ($queue) {
                DeliverWebhook::dispatch($delivery->id)->afterCommit();
            }
        }

        return $event;
    }
}
