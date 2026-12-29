<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Platform\Models\SupportTicket;
use App\Domain\Platform\Services\SupportService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Back-office inbox: NGUZO staff list, open, reply to and close merchant tickets. */
class SupportController extends Controller
{
    public function __construct(private readonly SupportService $service) {}

    public function index(Request $request): JsonResponse
    {
        $q = SupportTicket::query()->with('business', 'user', 'assignedTo');

        if ($status = $request->string('status')->toString()) {
            abort_unless(in_array($status, ['open', 'answered', 'closed'], true), 422);
            $q->where('status', $status);
        }
        if ($category = $request->string('category')->toString()) {
            $q->where('category', $category);
        }
        if ($search = $request->string('q')->toString()) {
            $q->where(function ($qq) use ($search) {
                $qq->where('number', 'ilike', "%{$search}%")
                    ->orWhere('subject', 'ilike', "%{$search}%");
            });
        }

        $page = $q->orderByRaw("CASE status WHEN 'open' THEN 0 WHEN 'answered' THEN 1 ELSE 2 END")
            ->orderByDesc('created_at')
            ->paginate(25);

        return response()->json([
            'data' => $page->getCollection()->map(fn (SupportTicket $t) => $this->listRow($t)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => [
                'open' => SupportTicket::where('status', 'open')->count(),
                'answered' => SupportTicket::where('status', 'answered')->count(),
                'closed' => SupportTicket::where('status', 'closed')->count(),
            ],
        ]);
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        $ticket->load('business', 'user', 'assignedTo');

        return response()->json(['data' => array_merge($ticket->toPortal(), [
            'user' => ['id' => $ticket->user->id, 'name' => $ticket->user->name, 'email' => $ticket->user->email, 'phone' => $ticket->user->phone],
            'assigned_to' => $ticket->assignedTo ? ['id' => $ticket->assignedTo->id, 'name' => $ticket->assignedTo->name] : null,
        ])]);
    }

    public function reply(Request $request, SupportTicket $ticket): JsonResponse
    {
        $data = $request->validate([
            'reply' => ['required', 'string', 'min:2', 'max:5000'],
            'close' => ['nullable', 'boolean'],
        ]);
        $ticket = $this->service->reply($ticket, $request->user(), $data['reply']);
        if (! empty($data['close'])) {
            $ticket = $this->service->close($ticket, $request->user());
        }

        return $this->show($ticket);
    }

    public function close(Request $request, SupportTicket $ticket): JsonResponse
    {
        $ticket = $this->service->close($ticket, $request->user());

        return $this->show($ticket);
    }

    public function update(Request $request, SupportTicket $ticket): JsonResponse
    {
        $data = $request->validate([
            'priority' => ['nullable', Rule::in(['normal', 'high'])],
            'assigned_to' => ['nullable', 'string'],
        ]);
        $ticket->fill($data)->save();

        return $this->show($ticket);
    }

    private function listRow(SupportTicket $t): array
    {
        return [
            'id' => $t->id,
            'number' => $t->number,
            'subject' => $t->subject,
            'category' => $t->category,
            'status' => $t->status,
            'priority' => $t->priority,
            'from' => ['name' => $t->user?->name, 'email' => $t->reply_email],
            'business' => $t->business ? ['id' => $t->business->id, 'name' => $t->business->displayName(), 'code' => $t->business->code] : null,
            'assigned_to' => $t->assignedTo ? ['id' => $t->assignedTo->id, 'name' => $t->assignedTo->name] : null,
            'answered_at' => $t->answered_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ];
    }
}
