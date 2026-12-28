<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Collections\Connections\ProviderCatalog;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Models\ProviderRoutingRule;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin CRUD for the provider routing rules an operator pays by. First match
 * wins, business-scope before platform-scope, highest priority first.
 */
class ProviderRoutingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $rules = ProviderRoutingRule::query()
            ->when($request->query('business_id'), fn ($q, $id) => $q->where('business_id', $id))
            ->orderByRaw('CASE WHEN business_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $rules]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $rule = ProviderRoutingRule::create($this->validated($request) + ['created_by' => $request->user()?->id]);
        $audit->record('provider_routing.created', $rule, $rule->only([
            'business_id', 'channel', 'operator', 'min_amount', 'max_amount', 'provider', 'priority', 'enabled',
        ]), actor: $request->user());

        return response()->json(['data' => $rule], 201);
    }

    public function update(Request $request, ProviderRoutingRule $rule, AuditLogger $audit): JsonResponse
    {
        $before = $rule->only(['channel', 'operator', 'min_amount', 'max_amount', 'provider', 'priority', 'enabled']);
        $rule->update($this->validated($request, $rule));
        $audit->record('provider_routing.updated', $rule, ['before' => $before, 'after' => $rule->fresh()->only(array_keys($before))], actor: $request->user());

        return response()->json(['data' => $rule]);
    }

    public function destroy(Request $request, ProviderRoutingRule $rule, AuditLogger $audit): JsonResponse
    {
        $snapshot = $rule->only(['business_id', 'channel', 'operator', 'min_amount', 'max_amount', 'provider', 'priority']);
        $rule->delete();
        $audit->record('provider_routing.deleted', null, $snapshot, actor: $request->user());

        return response()->json([], 204);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ProviderRoutingRule $rule = null): array
    {
        return $request->validate([
            'business_id' => ['nullable', 'string', 'exists:businesses,id'],
            'channel' => ['nullable', Rule::in(['mobile_money', 'bank'])],
            'operator' => ['nullable', Rule::enum(MobileOperator::class)],
            'min_amount' => ['nullable', 'integer', 'min:1'],
            'max_amount' => ['nullable', 'integer', 'min:1', 'gte:min_amount'],
            'provider' => ['required', Rule::in(ProviderCatalog::MOBILE)],
            'priority' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'enabled' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
    }
}
