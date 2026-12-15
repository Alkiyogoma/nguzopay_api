<?php

namespace App\Http\Controllers\Api\V1\Collections;

use App\Exceptions\ActionFailed;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Enums\MobileOperator;
use App\Domain\Collections\Reports\BeneficiariesReport;
use App\Domain\Identity\Services\StepUp;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Payouts\Models\Beneficiary;
use App\Domain\Payouts\Models\BeneficiaryGroup;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\BeneficiaryService;
use App\Domain\Payouts\Support\TanzanianBanks;
use App\Domain\Platform\Models\AuditLog;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Resources\PayoutResource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Saved recipients and their groups (P3-1, D-050). Anyone who sees payments can see them;
 * changing them needs the withdrawals permission and two-step verification, and pointing
 * one at another account (or importing a file) also needs the step-up check.
 */
class BeneficiaryController extends Controller
{
    private const HISTORY = [
        'beneficiary.created' => 'Added',
        'beneficiary.updated' => 'Edited',
        'beneficiary.account_changed' => 'Account changed',
        'beneficiary.name_checked' => 'Name checked',
        'beneficiary.archived' => 'Archived',
        'beneficiary.restored' => 'Restored',
    ];

    public function __construct(private readonly BeneficiaryService $service, private readonly AuditLogger $audit) {}

    public function index(Request $request, Business $business, BeneficiariesReport $report): JsonResponse
    {
        $this->authorize('viewPayments', $business);
        $query = $report->query($business, $report->filters($request));
        $page = (clone $query)->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => $page->getCollection()->map(fn (Beneficiary $b) => $this->present($b))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()],
            'links' => ['next' => $page->nextPageUrl(), 'prev' => $page->previousPageUrl()],
            'summary' => $report->summary($query, $business),
            'counts' => [
                'active' => $business->beneficiaries()->active()->count(),
                'archived' => $business->beneficiaries()->whereNotNull('archived_at')->count(),
                'groups' => $business->beneficiaryGroups()->count(),
            ],
        ]);
    }

    public function show(Request $request, Business $business, Beneficiary $beneficiary): JsonResponse
    {
        $this->authorize('viewPayments', $business);

        return response()->json($this->detail($request, $beneficiary));
    }

    public function store(Request $request, Business $business): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $b = $this->service->create($business, $this->validated($request, $business), $request->user());

        return response()->json($this->detail($request, $b), 201);
    }

    public function update(Request $request, Business $business, Beneficiary $beneficiary, StepUp $stepUp): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $data = $this->validated($request, $business, partial: true);
        if ($this->movesMoney($beneficiary, $data)) {
            $stepUp->confirm($request, $request->user(), 'beneficiaries.account');
        }

        return response()->json($this->detail($request, $this->service->update($beneficiary, $data, $request->user())));
    }

    public function nameCheck(Request $request, Business $business, Beneficiary $beneficiary): JsonResponse
    {
        $this->authorize('requestPayouts', $business);

        $beneficiary = $this->service->checkName($beneficiary, $request->user());
        $detail = $this->detail($request, $beneficiary);
        if (in_array($beneficiary->name_check, ['not_found', 'unavailable'], true)) {
            throw new ActionFailed($beneficiary->name_check_message ?: 'The name could not be checked.', 'name_check_failed', $detail);
        }

        return response()->json($detail);
    }

    /** Check up to 50 at once (after an import, or ones not checked yet). */
    public function nameCheckMany(Request $request, Business $business): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['string']]);

        $results = $business->beneficiaries()->active()->whereIn('id', $data['ids'])->get()
            ->map(fn (Beneficiary $b) => $this->service->checkName($b, $request->user()))
            ->countBy('name_check');

        return response()->json(['checked' => $results->sum(), 'results' => $results]);
    }

    public function archive(Request $request, Business $business, Beneficiary $beneficiary): JsonResponse
    {
        $this->authorize('requestPayouts', $business);

        return response()->json($this->detail($request, $this->service->archive($beneficiary, $request->user())));
    }

    public function restore(Request $request, Business $business, Beneficiary $beneficiary): JsonResponse
    {
        $this->authorize('requestPayouts', $business);

        return response()->json($this->detail($request, $this->service->restore($beneficiary, $request->user())));
    }

    /** Rows parsed from a CSV in the portal. dry_run previews; otherwise saves the new ones. */
    public function import(Request $request, Business $business, StepUp $stepUp): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $data = $request->validate([
            'dry_run' => ['boolean'],
            'rows' => ['required', 'array', 'min:1', 'max:'.BeneficiaryService::IMPORT_MAX],
            'rows.*' => ['array'],
            'rows.*.name' => ['nullable', 'string', 'max:200'],
            'rows.*.account' => ['nullable', 'string', 'max:60'],
            'rows.*.network' => ['nullable', 'string', 'max:40'],
            'rows.*.bank' => ['nullable', 'string', 'max:100'],
            'rows.*.reference' => ['nullable', 'string', 'max:60'],
            'rows.*.group' => ['nullable', 'string', 'max:100'],
            'rows.*.phone' => ['nullable', 'string', 'max:30'],
            'rows.*.amount' => ['nullable', 'string', 'max:20'],
        ]);
        $dry = (bool) ($data['dry_run'] ?? false);
        if (! $dry) {
            $stepUp->confirm($request, $request->user(), 'beneficiaries.import');
        }

        return response()->json(['data' => $this->service->import($business, $data['rows'], $request->user(), $dry)]);
    }

    public function move(Request $request, Business $business): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:1000'],
            'ids.*' => ['string'],
            'group_id' => ['nullable', 'string', Rule::exists('beneficiary_groups', 'id')->where('business_id', $business->id)],
        ]);

        return response()->json(['moved' => $this->service->moveToGroup($business, $data['ids'], $data['group_id'] ?? null, $request->user())]);
    }

    // ── Groups ─────────────────────────────────────────────────────────

    public function groups(Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);
        $paid = fn ($q) => $q->where('payouts.status', 'completed');

        $groups = $business->beneficiaryGroups()->orderBy('name')
            ->withCount(['beneficiaries as members' => fn ($q) => $q->whereNull('archived_at')])
            ->withCount(['beneficiaries as attention' => fn ($q) => $q->whereNull('archived_at')->whereIn('name_check', ['mismatch', 'not_found'])])
            ->withSum(['beneficiaries as usual_total' => fn ($q) => $q->whereNull('archived_at')], 'default_amount')
            ->get();
        $paidByGroup = Payout::query()->where('payouts.business_id', $business->id)->tap($paid)
            ->join('beneficiaries', 'beneficiaries.id', '=', 'payouts.beneficiary_id')
            ->whereNotNull('beneficiaries.group_id')->groupBy('beneficiaries.group_id')
            ->selectRaw('beneficiaries.group_id as gid, sum(payouts.amount) as total')->pluck('total', 'gid');

        return response()->json([
            'data' => $groups->map(fn (BeneficiaryGroup $g) => [
                'id' => $g->id,
                'name' => $g->name,
                'description' => $g->description,
                'members' => (int) $g->members,
                'attention' => (int) $g->attention,
                'usual_total' => (int) $g->usual_total,
                'paid' => (int) ($paidByGroup[$g->id] ?? 0),
            ])->all(),
            'ungrouped' => $business->beneficiaries()->active()->whereNull('group_id')->count(),
        ]);
    }

    public function storeGroup(Request $request, Business $business): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $group = $business->beneficiaryGroups()->create($this->groupData($request, $business));
        $this->audit->record('beneficiary_group.created', $group, ['name' => $group->name], business: $business);

        return response()->json(['data' => $group->only('id', 'name', 'description')], 201);
    }

    public function updateGroup(Request $request, Business $business, BeneficiaryGroup $beneficiaryGroup): JsonResponse
    {
        $this->authorize('requestPayouts', $business);
        $group = $beneficiaryGroup;
        $group->update($this->groupData($request, $business, $group));
        $this->audit->record('beneficiary_group.updated', $group, ['name' => $group->name], business: $business);

        return response()->json(['data' => $group->only('id', 'name', 'description')]);
    }

    /** The members stay saved; they just have no group. */
    public function destroyGroup(Request $request, Business $business, BeneficiaryGroup $beneficiaryGroup): JsonResponse
    {
        $this->authorize('requestPayouts', $business);

        return response()->json(['message' => 'Group deleted.', 'beneficiaries' => $this->service->deleteGroup($beneficiaryGroup, $request->user())]);
    }

    // ── Helpers ────────────────────────────────────────────────────────

    private function validated(Request $request, Business $business, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:150'],
            'reference' => ['nullable', 'string', 'max:40'],
            'channel' => [$req, Rule::in(['mobile_money', 'bank'])],
            'operator' => ['nullable', Rule::enum(MobileOperator::class)],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'account_number' => [$req, 'string', 'max:40'],
            'group_id' => ['nullable', 'string', Rule::exists('beneficiary_groups', 'id')->where('business_id', $business->id)],
            'phone' => ['nullable', 'string', 'max:20'],
            'default_amount' => ['nullable', 'integer', 'min:1', 'max:10000000000'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
    }

    private function groupData(Request $request, Business $business, ?BeneficiaryGroup $group = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:80', Rule::unique('beneficiary_groups')->where('business_id', $business->id)->ignore($group?->id)],
            'description' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /** True when the edit would send future money somewhere else. */
    private function movesMoney(Beneficiary $b, array $data): bool
    {
        $channel = $data['channel'] ?? $b->channel;
        $account = null;
        if (isset($data['account_number'])) {
            $account = $channel === 'mobile_money'
                ? (PhoneNumber::tryNormalize($data['account_number']) ?? $data['account_number'])
                : preg_replace('/\s+/', '', $data['account_number']);
        }

        return $channel !== $b->channel
            || ($account !== null && $account !== $b->account_number)
            || ($channel === 'mobile_money' && ! empty($data['operator']) && $data['operator'] !== $b->operator?->value)
            || ($channel === 'bank' && isset($data['bank_name']) && TanzanianBanks::codeFor($data['bank_name']) !== $b->bank_code);
    }

    private function present(Beneficiary $b): array
    {
        return [
            'id' => $b->id,
            'name' => $b->name,
            'reference' => $b->reference,
            'channel' => $b->channel,
            'operator' => $b->operator?->value,
            'bank_code' => $b->bank_code,
            'bank_name' => $b->bankName(),
            'via' => $b->via(),
            'account_number' => $b->account_number,
            'group' => $b->group ? ['id' => $b->group->id, 'name' => $b->group->name] : null,
            'phone' => $b->phone,
            'default_amount' => $b->default_amount,
            'notes' => $b->notes,
            'name_check' => $b->name_check,
            'name_check_label' => Beneficiary::CHECKS[$b->name_check] ?? $b->name_check,
            'registered_name' => $b->registered_name,
            'name_check_message' => $b->name_check_message,
            'name_checked_at' => $b->name_checked_at?->toIso8601String(),
            'archived' => $b->archived_at !== null,
            'paid_total' => (int) ($b->paid_total ?? 0),
            'paid_count' => (int) ($b->paid_count ?? 0),
            'last_paid_at' => $b->last_paid_at ? Carbon::parse($b->last_paid_at)->toIso8601String() : null,
            'created_at' => $b->created_at?->toIso8601String(),
        ];
    }

    private function detail(Request $request, Beneficiary $b): array
    {
        $paid = fn ($q) => $q->where('payouts.status', 'completed');
        $b = Beneficiary::whereKey($b->id)->with('group:id,name', 'creator:id,name,email')
            ->withSum(['payouts as paid_total' => $paid], 'amount')
            ->withCount(['payouts as paid_count' => $paid])
            ->withMax(['payouts as last_paid_at' => $paid], 'created_at')
            ->firstOrFail();

        $history = AuditLog::with('user:id,name,email')->where('subject_type', 'beneficiary')->where('subject_id', $b->id)
            ->whereIn('action', array_keys(self::HISTORY))->orderByDesc('id')->limit(30)->get()
            ->map(fn (AuditLog $log) => [
                'action' => $log->action,
                'label' => self::HISTORY[$log->action],
                'at' => $log->created_at?->toIso8601String(),
                'by' => $log->user ? ($log->user->name ?? $log->user->email) : 'System',
                'details' => array_filter([
                    'result' => isset($log->properties['result']) ? (Beneficiary::CHECKS[$log->properties['result']] ?? null) : null,
                    'account' => $log->action === 'beneficiary.account_changed' ? ($log->properties['account'] ?? null) : null,
                ]),
            ]);

        return [
            'data' => $this->present($b) + ['created_by' => $b->creator?->name ?? $b->creator?->email],
            'payouts' => PayoutResource::collection($b->payouts()->with('requestedBy')->latest()->limit(10)->get())->resolve($request),
            'history' => $history,
        ];
    }
}
