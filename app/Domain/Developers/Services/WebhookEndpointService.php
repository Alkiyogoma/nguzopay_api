<?php

namespace App\Domain\Developers\Services;

use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Models\WebhookEndpoint;
use App\Domain\Developers\Support\SafeUrl;
use App\Domain\Developers\Support\UnsafeUrl;
use App\Domain\Identity\Models\User;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Merchant webhook endpoints (D-038). Each is tied to one API key with that key's callback URL.
 * Secrets are "whsec_" + 40 characters, shown on create and roll only.
 */
class WebhookEndpointService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{0: WebhookEndpoint, 1: string} */
    public function create(ApiKey $key, array $data, User $actor): array
    {
        if ($key->webhookEndpoint()->exists()) {
            throw ValidationException::withMessages(['url' => 'This API key already has a webhook endpoint.']);
        }
        $this->checkUrl($data['url']);

        $secret = 'whsec_'.Str::random(40);
        $endpoint = new WebhookEndpoint([
            'url' => $data['url'],
            'description' => $data['description'] ?? null,
            'events' => array_values(array_unique($data['events'])),
            'enabled' => true,
        ]);
        $endpoint->id = $endpoint->newUniqueId();
        $endpoint->api_key_id = $key->id;
        $endpoint->created_by = $actor->id;
        $endpoint->secret = $secret;
        $endpoint->save();

        $this->audit->record('webhook_endpoint.created', $endpoint, ['url' => $endpoint->url, 'events' => $endpoint->events, 'api_key_id' => $key->id], actor: $actor, business: $key->loadMissing('business')->business);

        return [$endpoint, $secret];
    }

    public function update(WebhookEndpoint $endpoint, array $data, User $actor): WebhookEndpoint
    {
        if (isset($data['url']) && $data['url'] !== $endpoint->url) {
            $this->checkUrl($data['url']);
        }

        $endpoint->fill(array_intersect_key($data, array_flip(['url', 'description'])));
        if (isset($data['events'])) {
            $endpoint->events = array_values(array_unique($data['events']));
        }
        if (array_key_exists('enabled', $data)) {
            $endpoint->enabled = (bool) $data['enabled'];
            if ($endpoint->enabled) {
                $endpoint->disabled_reason = null;
                $endpoint->consecutive_failures = 0;
            }
        }
        $changes = array_keys($endpoint->getDirty());
        $endpoint->save();

        $this->audit->record('webhook_endpoint.updated', $endpoint, ['changed' => $changes, 'url' => $endpoint->url], actor: $actor, business: $endpoint->loadMissing('apiKey.business')->apiKey?->business);

        return $endpoint;
    }

    public function rollSecret(WebhookEndpoint $endpoint, User $actor): string
    {
        $secret = 'whsec_'.Str::random(40);
        $endpoint->secret = $secret;
        $endpoint->save();
        $this->audit->record('webhook_endpoint.secret_rolled', $endpoint, ['url' => $endpoint->url], actor: $actor, business: $endpoint->loadMissing('apiKey.business')->apiKey?->business);

        return $secret;
    }

    public function delete(WebhookEndpoint $endpoint, User $actor): void
    {
        $this->audit->record('webhook_endpoint.deleted', $endpoint, ['url' => $endpoint->url], actor: $actor, business: $endpoint->loadMissing('apiKey.business')->apiKey?->business);
        $endpoint->delete();
    }

    /** Send a failed or pending delivery again now. */
    public function redeliver(WebhookDelivery $delivery, User $actor): WebhookDelivery
    {
        if ($delivery->status === 'succeeded') {
            throw ValidationException::withMessages(['delivery' => 'This delivery already succeeded.']);
        }
        $delivery->loadMissing('event', 'endpoint.apiKey.business');
        $delivery->forceFill(['status' => 'pending', 'next_attempt_at' => now()])->save();
        $this->audit->record('webhook_delivery.resent', $delivery, ['event' => $delivery->event?->type], actor: $actor, business: $delivery->endpoint?->apiKey?->business);

        return $delivery;
    }

    private function checkUrl(string $url): void
    {
        try {
            SafeUrl::check($url);
        } catch (UnsafeUrl $e) {
            throw ValidationException::withMessages(['url' => $e->getMessage()]);
        }
    }
}
