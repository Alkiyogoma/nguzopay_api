<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Platform\Models\SupportTicket;
use App\Domain\Platform\Services\SupportService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SupportController extends Controller
{
    public function __construct(private readonly SupportService $service) {}

    public function index(Request $request): JsonResponse
    {
        $tickets = SupportTicket::where('user_id', $request->user()->id)
            ->with('business')
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map(fn (SupportTicket $t) => $t->toPortal());

        return response()->json(['data' => $tickets, 'support_email' => config('nguzopay.support.email'), 'whatsapp' => config('nguzopay.support.whatsapp')]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'business_id' => ['nullable', 'string'],
            'category' => ['required', Rule::in(SupportTicket::CATEGORIES)],
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000'],
            'reply_email' => ['nullable', 'email', 'max:150'],
            'reply_phone' => ['nullable', 'string', 'max:20'],
            'priority' => ['nullable', Rule::in(['normal', 'high'])],
        ]);

        $ticket = $this->service->open($request->user(), $data);

        return response()->json(['data' => $ticket->toPortal()], 201);
    }
}
