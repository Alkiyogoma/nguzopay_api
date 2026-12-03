<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Services\FeeStatementService;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Connections\ProviderAccounts;
use App\Domain\Collections\Connections\ProviderCatalog;
use App\Domain\Identity\Services\StepUp;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** NGUZO operations: each business's providers (D-043) and the monthly fee statements. */
class ProviderAdminController extends Controller
{
    public function __construct(private readonly ProviderAccounts $accounts) {}

    public function business(Business $business): JsonResponse
    {
        return response()->json(['data' => $this->accounts->overview($business)]);
    }

    /** Switch a provider off for a business (reason given), or back on (no reason). */
    public function block(Request $request, Business $business, string $provider): JsonResponse
    {
        abort_unless(ProviderCatalog::get($provider), 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $this->accounts->block($business, $provider, $data['reason'] ?? null, $request->user());

        return response()->json(['data' => $this->accounts->overview($business)]);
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
