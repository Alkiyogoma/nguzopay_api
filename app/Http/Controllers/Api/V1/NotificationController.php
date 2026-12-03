<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\Models\Business;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Notifications\Models\SmsMessage;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** SMS receipts and invoices (D-040): the business's settings and the messages sent. */
class NotificationController extends Controller
{
    public function show(Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);

        return response()->json(['data' => $this->settings($business)]);
    }

    public function update(Request $request, Business $business, AuditLogger $audit): JsonResponse
    {
        $this->authorize('update', $business);
        $data = $request->validate([
            'receipts' => ['required', 'boolean'],
            'invoices' => ['required', 'boolean'],
            'language' => ['required', Rule::in(['sw', 'en'])],
        ]);

        $business->forceFill(['sms_receipts' => $data['receipts'], 'sms_invoices' => $data['invoices'], 'sms_language' => $data['language']])->save();
        $audit->record('business.sms_settings_changed', $business, $data, actor: $request->user());

        return response()->json(['data' => $this->settings($business)]);
    }

    public function messages(Request $request, Business $business): JsonResponse
    {
        $this->authorize('viewPayments', $business);
        $f = $request->validate([
            'status' => ['nullable', Rule::in(['queued', 'sent', 'failed'])],
            'purpose' => ['nullable', Rule::in(['receipt', 'invoice'])],
        ]);

        $page = SmsMessage::where('business_id', $business->id)
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['purpose'] ?? null, fn ($q, $p) => $q->where('purpose', $p))
            ->latest()->paginate(min(100, (int) $request->query('per_page', 25)));

        return response()->json([
            'data' => collect($page->items())->map(fn (SmsMessage $m) => [
                'id' => $m->id,
                'purpose' => $m->purpose,
                'subject_id' => $m->subject_id,
                'sender_id' => $m->sender_id,
                'to' => PhoneNumber::mask($m->to),
                'body' => $m->body,
                'segments' => $m->segments,
                'status' => $m->status,
                'error' => $m->error,
                'sent_at' => $m->sent_at?->toIso8601String(),
                'created_at' => $m->created_at?->toIso8601String(),
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'summary' => [
                'sent_30d' => SmsMessage::where('business_id', $business->id)->where('status', 'sent')->where('created_at', '>=', now()->subDays(30))->count(),
                'segments_30d' => (int) SmsMessage::where('business_id', $business->id)->where('status', 'sent')->where('created_at', '>=', now()->subDays(30))->sum('segments'),
                'failed_30d' => SmsMessage::where('business_id', $business->id)->where('status', 'failed')->where('created_at', '>=', now()->subDays(30))->count(),
            ],
        ]);
    }

    private function settings(Business $business): array
    {
        $business->refresh();

        return [
            'receipts' => (bool) $business->sms_receipts,
            'invoices' => (bool) $business->sms_invoices,
            'language' => $business->sms_language,
            'sender_id' => $business->smsSenderId(),
            'branded' => $business->smsSenderId() !== (string) config('nguzopay.sms.default_sender_id'),
        ];
    }
}
