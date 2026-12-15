<?php

namespace App\Http\Resources;

use App\Domain\Developers\Models\ApiKey;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ApiKey */
class ApiKeyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'prefix' => $this->prefix,
            'scopes' => $this->scopes,
            'has_signing_secret' => ($this->resource->getAttributes()['signing_secret'] ?? null) !== null,
            'require_signature' => (bool) $this->require_signature,
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'last_used_ip' => $this->last_used_ip,
            'expires_at' => $this->expires_at?->toIso8601String(),
            'revoked_at' => $this->revoked_at?->toIso8601String(),
            'status' => $this->revoked_at ? 'revoked' : ($this->expires_at?->isPast() ? 'expired' : 'active'),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'webhook' => $this->whenLoaded('webhookEndpoint', fn () => $this->webhookEndpoint ? [
                'id' => $this->webhookEndpoint->id,
                'url' => $this->webhookEndpoint->url,
                'description' => $this->webhookEndpoint->description,
                'events' => $this->webhookEndpoint->events,
                'enabled' => (bool) $this->webhookEndpoint->enabled,
                'disabled_reason' => $this->webhookEndpoint->disabled_reason,
                'last_success_at' => $this->webhookEndpoint->last_success_at?->toIso8601String(),
                'last_failure_at' => $this->webhookEndpoint->last_failure_at?->toIso8601String(),
            ] : null),
        ];
    }
}
