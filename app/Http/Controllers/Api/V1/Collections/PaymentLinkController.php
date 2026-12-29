<?php

namespace App\Http\Controllers\Api\V1\Collections;

use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\PaymentLink;
use App\Domain\Collections\Services\PaymentLinkService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PaymentLinkController extends Controller
{
    public function __construct(private readonly PaymentLinkService $service) {}

    public function index(Request $request, Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);

        $query = PaymentLink::where('business_id', $business->id);
        if ($status = $request->query('status')) {
            $query->whereIn('status', explode(',', (string) $status));
        } else {
            $query->whereIn('status', [PaymentLink::STATUS_ACTIVE, PaymentLink::STATUS_PAUSED]);
        }
        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($qq) => $qq->where('name', 'ilike', "%{$q}%")->orWhere('title', 'ilike', "%{$q}%")->orWhere('slug', 'ilike', "%{$q}%"));
        }

        $links = $query->orderByDesc('created_at')
            ->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => $links->getCollection()->map(fn (PaymentLink $l) => $l->toPortal())->values(),
            'meta' => ['total' => $links->total(), 'per_page' => $links->perPage(), 'current_page' => $links->currentPage(), 'last_page' => $links->lastPage()],
        ]);
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->authorize('collect', $business);
        $data = $this->validated($request);

        $link = $this->service->create($business, $data, $request->user());

        return response()->json(['data' => $link->toPortal()], 201);
    }

    public function show(Business $business, PaymentLink $paymentLink): JsonResponse
    {
        $this->authorize('viewPayments', $business);
        abort_unless($paymentLink->business_id === $business->id, 404);

        return response()->json(['data' => $paymentLink->toPortal()]);
    }

    public function update(Request $request, Business $business, PaymentLink $paymentLink): JsonResponse
    {
        $this->authorize('collect', $business);
        abort_unless($paymentLink->business_id === $business->id, 404);

        $data = $this->validated($request, update: true);
        $link = $this->service->update($paymentLink, $data, $request->user());

        return response()->json(['data' => $link->toPortal()]);
    }

    public function pause(Request $request, Business $business, PaymentLink $paymentLink): JsonResponse
    {
        $this->authorize('collect', $business);
        abort_unless($paymentLink->business_id === $business->id, 404);

        return response()->json(['data' => $this->service->pause($paymentLink, $request->user())->toPortal()]);
    }

    public function resume(Request $request, Business $business, PaymentLink $paymentLink): JsonResponse
    {
        $this->authorize('collect', $business);
        abort_unless($paymentLink->business_id === $business->id, 404);

        return response()->json(['data' => $this->service->resume($paymentLink, $request->user())->toPortal()]);
    }

    public function destroy(Request $request, Business $business, PaymentLink $paymentLink): JsonResponse
    {
        $this->authorize('collect', $business);
        abort_unless($paymentLink->business_id === $business->id, 404);

        return response()->json(['data' => $this->service->archive($paymentLink, $request->user())->toPortal()]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $update = false): array
    {
        $required = $update ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$required, 'string', 'max:80'],
            'title' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'mode' => [$required, Rule::in(PaymentLink::MODES)],
            'amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'min_amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'max_amount' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000000'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'collect_name' => ['sometimes', 'boolean'],
            'collect_email' => ['sometimes', 'boolean'],
            'collect_phone' => ['sometimes', 'boolean'],
            'reference_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'reference_required' => ['sometimes', 'boolean'],
            'success_message' => ['sometimes', 'nullable', 'string', 'max:500'],
            'success_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
        ]);
    }
}
