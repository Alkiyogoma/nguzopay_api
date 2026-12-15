<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ActionFailed;
use App\Domain\Business\Models\Business;
use App\Domain\Developers\Jobs\DeliverWebhook;
use App\Domain\Developers\Models\ApiKey;
use App\Domain\Developers\Models\ApiRequestLog;
use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Models\WebhookEndpoint;
use App\Domain\Developers\Services\WebhookEndpointService;
use App\Domain\Developers\Webhooks\WebhookDispatcher;
use App\Domain\Developers\Webhooks\WebhookEvents;
use App\Domain\Developers\Webhooks\WebhookSender;
use App\Domain\Identity\Services\StepUp;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Developer portal (D-038, D-039): each API key's webhook endpoint, its deliveries, and API request logs. */
class DeveloperController extends Controller
{
    public function __construct(private readonly WebhookEndpointService $endpoints) {}

    public function endpoints(Business $business): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);

        $endpoints = $business->webhookEndpoints()->with('apiKey:id,name,prefix,revoked_at')->latest('webhook_endpoints.created_at')->get();

        return response()->json([
            'data' => $endpoints->map(fn (WebhookEndpoint $e) => $this->endpoint($e)),
            'events' => collect(WebhookEvents::ALL)->map(fn ($label, $value) => compact('value', 'label'))->values(),
        ]);
    }

    public function storeEndpoint(Request $request, Business $business, ApiKey $apiKey, StepUp $stepUp): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        abort_unless($apiKey->business_id === $business->id, 404);
        $data = $this->validated($request, creating: true);
        $stepUp->confirm($request, $request->user(), 'webhooks.create');

        [$webhookEndpoint, $secret] = $this->endpoints->create($apiKey, $data, $request->user());

        return response()->json(['data' => $this->endpoint($webhookEndpoint->load('apiKey:id,name,prefix,revoked_at')), 'secret' => $secret], 201);
    }

    public function updateEndpoint(Request $request, Business $business, WebhookEndpoint $webhookEndpoint, StepUp $stepUp): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $this->assertOwned($business, $webhookEndpoint);
        $data = $this->validated($request, creating: false);
        // Pointing business events at a new address needs the same proof as creating it.
        if (isset($data['url']) && $data['url'] !== $webhookEndpoint->url) {
            $stepUp->confirm($request, $request->user(), 'webhooks.update');
        }

        return response()->json(['data' => $this->endpoint($this->endpoints->update($webhookEndpoint, $data, $request->user())->load('apiKey:id,name,prefix,revoked_at'))]);
    }

    public function rollSecret(Request $request, Business $business, WebhookEndpoint $webhookEndpoint, StepUp $stepUp): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $this->assertOwned($business, $webhookEndpoint);
        $stepUp->confirm($request, $request->user(), 'webhooks.roll_secret');

        return response()->json(['data' => $this->endpoint($webhookEndpoint->load('apiKey:id,name,prefix,revoked_at')), 'secret' => $this->endpoints->rollSecret($webhookEndpoint, $request->user())]);
    }

    public function destroyEndpoint(Request $request, Business $business, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $this->assertOwned($business, $webhookEndpoint);
        $this->endpoints->delete($webhookEndpoint, $request->user());

        return response()->json(null, 204);
    }

    /** Sends a "ping" now and returns how the endpoint answered. */
    public function test(Business $business, WebhookEndpoint $webhookEndpoint, WebhookDispatcher $dispatcher, WebhookSender $sender): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $this->assertOwned($business, $webhookEndpoint);
        abort_unless($webhookEndpoint->enabled, 422, 'Switch the endpoint on first.');

        $webhookDelivery = $sender->attempt($dispatcher->ping($webhookEndpoint));
        $data = $this->deliveryData($webhookDelivery->load('event'), withBody: true);
        if ($webhookDelivery->status !== 'succeeded') {
            throw new ActionFailed('Your endpoint did not accept the ping: '.($webhookDelivery->last_error ?: 'no 2xx answer').'.', 'webhook_ping_failed', $data);
        }

        return response()->json(['data' => $data]);
    }

    public function deliveries(Request $request, Business $business, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $this->assertOwned($business, $webhookEndpoint);
        $f = $request->validate(['status' => ['nullable', Rule::in(['pending', 'succeeded', 'failed'])]]);

        $page = $webhookEndpoint->deliveries()->with('event')
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest()->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => collect($page->items())->map(fn ($d) => $this->deliveryData($d)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function delivery(Business $business, WebhookDelivery $webhookDelivery): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        abort_unless($webhookDelivery->loadMissing('endpoint.apiKey')->endpoint?->apiKey?->business_id === $business->id, 404);

        return response()->json(['data' => $this->deliveryData($webhookDelivery->load('event'), withBody: true)]);
    }

    public function resend(Request $request, Business $business, WebhookDelivery $webhookDelivery): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        abort_unless($webhookDelivery->loadMissing('endpoint.apiKey')->endpoint?->apiKey?->business_id === $business->id, 404);

        $webhookDelivery = $this->endpoints->redeliver($webhookDelivery, $request->user());
        DeliverWebhook::dispatch($webhookDelivery->id);

        return response()->json(['data' => $this->deliveryData($webhookDelivery->refresh()->load('event'))], 202);
    }

    public function logs(Request $request, Business $business): JsonResponse
    {
        $this->authorize('manageApiKeys', $business);
        $f = $request->validate([
            'outcome' => ['nullable', Rule::in(['success', 'error'])],
            'api_key_id' => ['nullable', 'string'],
            'q' => ['nullable', 'string', 'max:64'],
        ]);

        $base = ApiRequestLog::where('business_id', $business->id);
        $page = (clone $base)->with('apiKey:id,name,prefix')
            ->when(($f['outcome'] ?? null) === 'success', fn ($q) => $q->where('status', '<', 400))
            ->when(($f['outcome'] ?? null) === 'error', fn ($q) => $q->where('status', '>=', 400))
            ->when($f['api_key_id'] ?? null, fn ($q, $id) => $q->where('api_key_id', $id))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('request_id', $s)->orWhere('path', 'like', '%'.$s.'%')->orWhere('idempotency_key', $s)))
            ->orderByDesc('id')->paginate(min(100, (int) $request->query('per_page', 50)));

        $since = now()->subDay();

        return response()->json([
            'data' => collect($page->items())->map(fn (ApiRequestLog $l) => [
                'id' => $l->id,
                'request_id' => $l->request_id,
                'method' => $l->method,
                'path' => $l->path,
                'status' => $l->status,
                'error_code' => $l->error_code,
                'signed' => $l->signed,
                'duration_ms' => $l->duration_ms,
                'ip' => $l->ip,
                'idempotency_key' => $l->idempotency_key,
                'api_key' => $l->apiKey ? ['id' => $l->apiKey->id, 'name' => $l->apiKey->name, 'prefix' => $l->apiKey->prefix] : null,
                'created_at' => $l->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => [
                'requests_24h' => (clone $base)->where('created_at', '>=', $since)->count(),
                'errors_24h' => (clone $base)->where('created_at', '>=', $since)->where('status', '>=', 400)->count(),
                'avg_ms_24h' => (int) round((float) (clone $base)->where('created_at', '>=', $since)->avg('duration_ms')),
            ],
        ]);
    }

    private function assertOwned(Business $business, WebhookEndpoint $endpoint): void
    {
        abort_unless($endpoint->loadMissing('apiKey')->apiKey?->business_id === $business->id, 404);
    }

    private function validated(Request $request, bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'url' => [$req, 'string', 'max:500', 'url:https,http'],
            'description' => ['nullable', 'string', 'max:120'],
            'events' => [$req, 'array', 'min:1'],
            'events.*' => ['string', Rule::in(['*', ...WebhookEvents::types()])],
            'enabled' => ['sometimes', 'boolean'],
        ]);
    }

    private function endpoint(WebhookEndpoint $e): array
    {
        $recent = $e->deliveries()->where('created_at', '>=', now()->subDay());

        return [
            'id' => $e->id,
            'api_key' => $e->apiKey ? ['id' => $e->apiKey->id, 'name' => $e->apiKey->name, 'prefix' => $e->apiKey->prefix, 'revoked_at' => $e->apiKey->revoked_at?->toIso8601String()] : null,
            'url' => $e->url,
            'description' => $e->description,
            'events' => $e->events,
            'enabled' => $e->enabled,
            'disabled_reason' => $e->disabled_reason,
            'consecutive_failures' => $e->consecutive_failures,
            'last_success_at' => $e->last_success_at?->toIso8601String(),
            'last_failure_at' => $e->last_failure_at?->toIso8601String(),
            'deliveries_24h' => (clone $recent)->count(),
            'failed_24h' => (clone $recent)->where(fn ($q) => $q->where('status', 'failed')->orWhere(fn ($w) => $w->where('status', 'pending')->where('attempts', '>', 0)))->count(),
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    private function deliveryData(WebhookDelivery $d, bool $withBody = false): array
    {
        return [
            'id' => $d->id,
            'endpoint_id' => $d->webhook_endpoint_id,
            'event_id' => $d->webhook_event_id,
            'event_type' => $d->event?->type,
            'status' => $d->status,
            'attempts' => $d->attempts,
            'next_attempt_at' => $d->next_attempt_at?->toIso8601String(),
            'last_status_code' => $d->last_status_code,
            'last_error' => $d->last_error,
            'duration_ms' => $d->duration_ms,
            'delivered_at' => $d->delivered_at?->toIso8601String(),
            'created_at' => $d->created_at?->toIso8601String(),
        ] + ($withBody ? ['request_body' => $d->event?->body(), 'response_excerpt' => $d->response_excerpt] : []);
    }
}
