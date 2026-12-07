<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Business\Models\Business;
use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Collections\Models\SuspenseItem;
use App\Domain\Collections\Reports\Admin\SuspenseReport;
use App\Domain\Collections\Services\SuspenseDesk;
use App\Domain\Identity\Services\StepUp;
use App\Domain\Platform\Models\AuditLog;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The exception desk (P2-1, D-049): money and money events NguzoPay could not match. One admin
 * proposes what to do with an item; a different admin approves it before any money moves.
 */
class SuspenseController extends Controller
{
    /** What each audit action reads as in an item's history. */
    private const HISTORY = [
        'suspense.created' => 'Put in suspense',
        'suspense.proposed' => 'Proposed',
        'suspense.withdrawn' => 'Proposal withdrawn',
        'suspense.rejected' => 'Proposal rejected',
        'suspense.assigned' => 'Assigned to a business',
        'suspense.refund_approved' => 'Refund approved',
        'suspense.refunded' => 'Refund sent',
        'suspense.written_off' => 'Written off',
        'suspense.dismissed' => 'Dismissed',
        'suspense.noted' => 'Note',
    ];

    private const EVENT_STATES = ['unmatched', 'needs_review', 'failed', 'rejected'];

    public function __construct(private readonly SuspenseDesk $desk) {}

    public function index(Request $request, SuspenseReport $report): JsonResponse
    {
        $filters = $report->filters($request);
        $query = $report->query(null, $filters);
        $page = (clone $query)->paginate(max(1, min(100, (int) $request->query('per_page', 25))));

        // Cards and tab counts cover the whole desk (other filters still apply), not just this tab.
        $desk = $report->query(null, array_diff_key($filters, ['stage' => 1, 'resolution' => 1]));
        $all = (clone $desk)->reorder()->setEagerLoads([]);
        $counts = (clone $all)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'data' => collect($page->items())->map->toAdmin()->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'summary' => $report->summary($desk, null),
            'counts' => [
                'open' => (int) ($counts['open'] ?? 0),
                'awaiting' => (int) (($counts['pending_approval'] ?? 0) + ($counts['refund_approved'] ?? 0)),
                'resolved' => (int) ($counts['resolved'] ?? 0),
                'events' => InboundEvent::whereIn('status', self::EVENT_STATES)->count(),
            ],
        ]);
    }

    public function show(Request $request, SuspenseItem $suspenseItem): JsonResponse
    {
        return response()->json($this->detail($suspenseItem, $request));
    }

    /** Businesses by name/code, or one business's open invoices by number, reference or control number. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'business_id' => ['nullable', 'string']]);
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], trim($data['q'] ?? '')).'%';

        if (! empty($data['business_id'])) {
            $business = Business::findOrFail($data['business_id']);
            $invoices = Invoice::with(['customer', 'controlNumber'])->where('business_id', $business->id)
                ->whereIn('status', [InvoiceStatus::Open, InvoiceStatus::PartiallyPaid])
                ->when(! empty($data['q']), fn ($q) => $q->where(fn ($w) => $w->where('number', 'like', $like)->orWhere('external_reference', 'like', $like)
                    ->orWhereHas('controlNumber', fn ($c) => $c->where('number', 'like', $like))
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like))))
                ->latest()->limit(10)->get();

            return response()->json(['data' => $invoices->map(fn (Invoice $i) => [
                'id' => $i->id, 'number' => $i->number, 'customer' => $i->customer?->name, 'control_number' => $i->controlNumber?->number,
                'balance' => $i->balance(), 'due_date' => $i->due_date?->toDateString(),
            ])]);
        }

        $businesses = Business::query()
            ->when(! empty($data['q']), fn ($q) => $q->where(fn ($w) => $w->where('code', 'like', $like)->orWhere('trading_name', 'like', $like)->orWhere('legal_name', 'like', $like)))
            ->orderBy('trading_name')->limit(10)->get();

        return response()->json(['data' => $businesses->map(fn (Business $b) => ['id' => $b->id, 'name' => $b->displayName(), 'code' => $b->code, 'status' => $b->status])]);
    }

    /** Provider notifications that did not end in a payment: the raw feed behind the desk. */
    public function events(Request $request): JsonResponse
    {
        $f = $request->validate([
            'status' => ['nullable', Rule::in(self::EVENT_STATES)],
            'provider' => ['nullable', 'string', 'max:20'],
            'q' => ['nullable', 'string', 'max:100'],
            'captured' => ['nullable', Rule::in(['yes', 'no'])],
        ]);
        $query = InboundEvent::query()->whereIn('status', ! empty($f['status']) ? [$f['status']] : self::EVENT_STATES)
            ->when(! empty($f['provider']), fn ($q) => $q->where('provider', $f['provider']))
            ->when(! empty($f['q']), fn ($q) => $q->where(fn ($w) => $w->where('event_key', 'like', '%'.$f['q'].'%')->orWhere('error', 'like', '%'.$f['q'].'%')))
            ->when(($f['captured'] ?? null) === 'yes', fn ($q) => $q->whereIn('id', SuspenseItem::whereNotNull('inbound_event_id')->select('inbound_event_id')))
            ->when(($f['captured'] ?? null) === 'no', fn ($q) => $q->whereNotIn('id', SuspenseItem::whereNotNull('inbound_event_id')->select('inbound_event_id')))
            ->latest('id');

        $page = (clone $query)->paginate(max(1, min(100, (int) $request->query('per_page', 25))));
        $items = SuspenseItem::whereIn('inbound_event_id', collect($page->items())->pluck('id'))->get(['id', 'reference', 'inbound_event_id'])->groupBy('inbound_event_id');
        $base = fn () => (clone $query)->reorder();

        return response()->json([
            'data' => collect($page->items())->map(fn (InboundEvent $e) => [
                'id' => $e->id, 'provider' => $e->provider, 'event_type' => $e->event_type, 'status' => $e->status, 'error' => $e->error,
                'signature_ok' => $e->signature_ok, 'reference' => $e->event_key, 'received_at' => $e->created_at?->toIso8601String(),
                'payload' => $e->payload,
                'suspense' => $items->get($e->id)?->map(fn ($s) => ['id' => $s->id, 'reference' => $s->reference])->values() ?? [],
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'summary' => [
                ['key' => 'events', 'label' => 'Events', 'value' => $base()->count(), 'format' => 'number'],
                ['key' => 'unmatched', 'label' => 'Unmatched', 'value' => $base()->where('status', 'unmatched')->count(), 'format' => 'number'],
                ['key' => 'review', 'label' => 'Needs review', 'value' => $base()->where('status', 'needs_review')->count(), 'format' => 'number'],
                ['key' => 'not_captured', 'label' => 'Not in suspense', 'value' => $base()->whereNotIn('id', SuspenseItem::whereNotNull('inbound_event_id')->select('inbound_event_id'))->count(), 'format' => 'number'],
            ],
        ]);
    }

    /** Open an item by hand: from a provider event (e.g. one received before the desk existed) or a note of money found elsewhere. */
    public function store(Request $request, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate([
            'inbound_event_id' => ['nullable', 'integer', 'exists:inbound_events,id'],
            'kind' => ['required', Rule::in(['manual', 'unmatched_payment'])],
            'provider' => ['required_without:inbound_event_id', 'nullable', 'string', 'max:20'],
            'amount' => ['nullable', 'integer', 'min:1', 'max:1000000000'],
            'provider_reference' => ['nullable', 'string', 'max:120'],
            'payer_phone' => ['nullable', 'string', 'max:20'],
            'payer_name' => ['nullable', 'string', 'max:120'],
            'summary' => ['required', 'string', 'min:5', 'max:255'],
        ]);

        $event = ! empty($data['inbound_event_id']) ? InboundEvent::find($data['inbound_event_id']) : null;
        // Holding money moves the ledger, so it needs the provider's own record of it.
        if ($data['kind'] === 'unmatched_payment' && (! $event || $event->status !== 'unmatched' || empty($data['amount']))) {
            throw ValidationException::withMessages(['kind' => 'Money can only be put in suspense from an unmatched provider payment, with its amount.']);
        }
        $stepUp->confirm($request, $request->user(), 'admin.suspense.create');

        $item = $this->desk->capture($data['kind'], $event?->provider ?? $data['provider'], $data['summary'], $data, $event, $request->user());

        return response()->json($this->detail($item, $request), 201);
    }

    public function propose(Request $request, SuspenseItem $suspenseItem, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(SuspenseItem::MONEY_ACTIONS)],
            'business_id' => ['required_if:action,assign', 'nullable', 'string'],
            'invoice_id' => ['nullable', 'string'],
            'refund_phone' => ['nullable', 'string', 'max:20'],
            'note' => ['required', 'string', 'min:5', 'max:255'],
        ]);
        $stepUp->confirm($request, $request->user(), 'admin.suspense.propose');

        return response()->json($this->detail($this->desk->propose($suspenseItem, $data['action'], $data, $request->user()), $request));
    }

    public function approve(Request $request, SuspenseItem $suspenseItem, StepUp $stepUp): JsonResponse
    {
        $stepUp->confirm($request, $request->user(), 'admin.suspense.approve');

        return response()->json($this->detail($this->desk->approve($suspenseItem, $request->user()), $request));
    }

    public function reject(Request $request, SuspenseItem $suspenseItem): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:255']]);

        return response()->json($this->detail($this->desk->reject($suspenseItem, $data['note'], $request->user()), $request));
    }

    public function withdraw(Request $request, SuspenseItem $suspenseItem): JsonResponse
    {
        return response()->json($this->detail($this->desk->withdraw($suspenseItem, $request->user()), $request));
    }

    /** The approved refund was sent (by hand, through the provider); book it with the transfer reference. */
    public function refunded(Request $request, SuspenseItem $suspenseItem, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'min:3', 'max:120']]);
        $stepUp->confirm($request, $request->user(), 'admin.suspense.refunded');

        return response()->json($this->detail($this->desk->markRefunded($suspenseItem, $data['reference'], $request->user()), $request));
    }

    public function dismiss(Request $request, SuspenseItem $suspenseItem, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:255']]);
        $stepUp->confirm($request, $request->user(), 'admin.suspense.dismiss');

        return response()->json($this->detail($this->desk->dismiss($suspenseItem, $data['note'], $request->user()), $request));
    }

    public function note(Request $request, SuspenseItem $suspenseItem): JsonResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'min:2', 'max:500']]);
        $this->desk->note($suspenseItem, $data['note'], $request->user());

        return response()->json($this->detail($suspenseItem, $request));
    }

    private function detail(SuspenseItem $item, Request $request): array
    {
        $item = $item->fresh(['business', 'payment', 'proposer', 'approver', 'resolver', 'event']);
        $me = $request->user()->id;

        $history = AuditLog::with('user:id,name,email')->where('subject_type', 'suspense_item')->where('subject_id', $item->id)
            ->whereIn('action', array_keys(self::HISTORY))->orderBy('id')->get()
            ->map(fn (AuditLog $log) => [
                'action' => $log->action,
                'label' => self::HISTORY[$log->action],
                'at' => $log->created_at?->toIso8601String(),
                'by' => $log->user ? ($log->user->name ?? $log->user->email) : 'System',
                'note' => $log->properties['note'] ?? null,
                'details' => array_intersect_key($log->properties ?? [], array_flip(['action', 'receipt', 'invoice', 'to', 'transfer', 'amount'])),
            ]);

        return [
            'data' => $item->toAdmin(),
            'event' => $item->event ? [
                'id' => $item->event->id, 'provider' => $item->event->provider, 'event_type' => $item->event->event_type, 'status' => $item->event->status,
                'error' => $item->event->error, 'signature_ok' => $item->event->signature_ok, 'received_at' => $item->event->created_at?->toIso8601String(),
                'payload' => $item->event->payload,
            ] : null,
            'history' => $history,
            // What this admin may do now; the server checks again on each action.
            'can' => [
                'propose' => $item->status === 'open',
                'dismiss' => $item->status === 'open' && ! $item->holds_money,
                'approve' => $item->status === 'pending_approval' && $item->proposed_by !== $me,
                'withdraw' => $item->status === 'pending_approval' && $item->proposed_by === $me,
                'refunded' => $item->status === 'refund_approved',
                'actions' => array_values(array_filter([
                    $item->amount && ($item->holds_money || $item->own_account) ? 'assign' : null,
                    $item->holds_money ? 'refund' : null,
                    $item->holds_money ? 'write_off' : null,
                ])),
            ],
        ];
    }
}
