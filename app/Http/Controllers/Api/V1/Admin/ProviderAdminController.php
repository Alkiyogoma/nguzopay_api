<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Services\FeeStatementService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Connections\ProviderCatalog;
use App\Domain\Collections\Connections\ProviderConnection;
use App\Domain\Collections\Models\Payment;
use App\Domain\Identity\Services\StepUp;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/** NGUZO operations: each business's providers (D-043) and the monthly fee statements. */
class ProviderAdminController extends Controller
{
    public function __construct(private readonly ProviderAccounts $accounts) {}

    /** Each provider for one business, with NGUZO's block and the last 30 days' use. */
    public function business(Business $business): JsonResponse
    {
        $saved = $this->accounts->saved($business)->load('blocker:id,name,email');
        $since = now()->subDays(30);
        $usage = Payment::where('business_id', $business->id)->where('status', 'succeeded')->where('paid_at', '>=', $since)
            ->groupBy('provider')->selectRaw('provider, count(*) as payments, sum(amount) as amount')->get()->keyBy('provider');
        $last = Payment::where('business_id', $business->id)->where('status', 'succeeded')
            ->groupBy('provider')->selectRaw('provider, max(paid_at) as last_paid_at')->pluck('last_paid_at', 'provider');

        $rows = array_map(function (array $row) use ($saved, $usage, $last) {
            $blocker = $saved->get($row['code'])?->blocker;
            $use = $usage->get($row['code']);
            $lastPaid = $last->get($row['code']);

            return $row + [
                'blocked_by' => $blocker ? ['id' => $blocker->id, 'name' => $blocker->name ?? $blocker->email] : null,
                'payments_30d' => (int) ($use->payments ?? 0),
                'amount_30d' => (int) ($use->amount ?? 0),
                'last_payment_at' => $lastPaid ? Carbon::parse($lastPaid)->toIso8601String() : null,
            ];
        }, $this->accounts->overview($business));

        $list = collect($rows);

        return response()->json([
            'data' => $rows,
            'summary' => [
                ['key' => 'active', 'label' => 'In use', 'value' => $list->where('active', true)->count(), 'format' => 'number'],
                ['key' => 'blocked', 'label' => 'Switched off by NguzoPay', 'value' => $list->where('blocked', true)->count(), 'format' => 'number'],
                ['key' => 'own', 'label' => 'Own accounts', 'value' => $list->where('mode', 'own')->count(), 'format' => 'number'],
                ['key' => 'amount', 'label' => 'Collected, last 30 days', 'value' => $list->sum('amount_30d'), 'format' => 'money'],
            ],
        ]);
    }

    /** Switch a provider off for a business (P1-1). The business is told by email. */
    public function block(Request $request, Business $business, string $provider, StepUp $stepUp): JsonResponse
    {
        abort_unless(ProviderCatalog::get($provider), 404);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);
        $stepUp->confirm($request, $request->user(), 'admin.providers.block');
        $this->accounts->block($business, $provider, $data['reason'], $request->user());

        return $this->business($business);
    }

    /** Switch it back on. */
    public function unblock(Request $request, Business $business, string $provider, StepUp $stepUp): JsonResponse
    {
        abort_unless(ProviderCatalog::get($provider), 404);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:255']]);
        $stepUp->confirm($request, $request->user(), 'admin.providers.unblock');
        $this->accounts->unblock($business, $provider, $data['note'] ?? null, $request->user());

        return $this->business($business);
    }

    /** Every provider currently switched off for a business, across the platform. */
    public function blocks(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'provider' => ['nullable', Rule::in(array_keys(ProviderCatalog::ALL))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = ProviderConnection::whereNotNull('blocked_at')
            ->when($data['provider'] ?? null, fn ($q, $p) => $q->where('provider', $p))
            ->when($data['q'] ?? null, function ($q, $term) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
                $q->where(fn ($w) => $w->where('blocked_reason', 'like', $like)
                    ->orWhereHas('business', fn ($b) => $b->where('trading_name', 'like', $like)->orWhere('legal_name', 'like', $like)->orWhere('code', 'like', $like)));
            });

        $all = ProviderConnection::whereNotNull('blocked_at');
        $page = (clone $query)->with('business', 'blocker:id,name,email')->latest('blocked_at')->paginate((int) ($data['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn (ProviderConnection $c) => [
                'id' => $c->id,
                'provider' => $c->provider,
                'provider_name' => ProviderCatalog::get($c->provider)['name'] ?? $c->provider,
                'business' => $c->business ? ['id' => $c->business->id, 'name' => $c->business->displayName(), 'code' => $c->business->code] : null,
                'mode' => $c->enabled ? $c->mode : 'off',
                'reason' => $c->blocked_reason,
                'blocked_at' => $c->blocked_at->toIso8601String(),
                'blocked_by' => $c->blocker ? ['id' => $c->blocker->id, 'name' => $c->blocker->name ?? $c->blocker->email] : null,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
            'links' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
            'summary' => [
                ['key' => 'blocks', 'label' => 'Switched off', 'value' => (clone $all)->count(), 'format' => 'number'],
                ['key' => 'businesses', 'label' => 'Businesses affected', 'value' => (clone $all)->distinct()->count('business_id'), 'format' => 'number'],
                ['key' => 'week', 'label' => 'Switched off this week', 'value' => (clone $all)->where('blocked_at', '>=', now()->subDays(7))->count(), 'format' => 'number'],
            ],
        ]);
    }

    public function statements(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in(['open', 'paid', 'waived'])]]);
        $page = FeeStatement::with('business')->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->latest('period_start')->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => collect($page->items())->map->toPortal(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => ['open' => (int) FeeStatement::where('status', 'open')->sum('total'), 'open_count' => FeeStatement::where('status', 'open')->count()],
        ]);
    }

    public function settle(Request $request, FeeStatement $feeStatement, FeeStatementService $service, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate(['action' => ['required', Rule::in(['paid', 'waive'])], 'note' => ['required', 'string', 'max:100']]);
        $stepUp->confirm($request, $request->user(), 'admin.fee_statements.settle');

        $statement = $data['action'] === 'paid'
            ? $service->markPaid($feeStatement, $data['note'], $request->user())
            : $service->waive($feeStatement, $data['note'], $request->user());

        return response()->json(['data' => $statement->load('business')->toPortal()]);
    }
}
