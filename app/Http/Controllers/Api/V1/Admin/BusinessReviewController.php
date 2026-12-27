<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Business\Enums\BusinessStatus;
use App\Domain\Business\Enums\DocumentStatus;
use App\Domain\Business\Enums\SenderIdStatus;
use App\Domain\Business\Models\Business;
use App\Domain\Business\Models\BusinessDocument;
use App\Domain\Business\Models\SmsSenderId;
use App\Domain\Business\Notifications\ChangesRequested;
use App\Domain\Business\Services\KycService;
use App\Domain\Business\Services\SenderIdService;
use App\Domain\Identity\Services\StepUp;
use App\Domain\Notifications\Jobs\SendSms;
use App\Domain\Platform\Services\AuditLogger;
use App\Http\Controllers\Controller;
use App\Http\Resources\BusinessResource;
use App\Http\Resources\DocumentResource;
use App\Http\Resources\MemberResource;
use App\Http\Resources\SenderIdResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BusinessReviewController extends Controller
{
    public function __construct(
        private readonly KycService $kyc,
        private readonly SenderIdService $senderIds,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate(['status' => ['nullable', Rule::enum(BusinessStatus::class)]]);

        return BusinessResource::collection(
            Business::query()
                ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
                ->when($request->query('q'), fn ($q, $term) => $q->where(fn ($q) => $q
                    ->where('legal_name', 'like', "%{$term}%")
                    ->orWhere('trading_name', 'like', "%{$term}%")
                    ->orWhere('code', $term)
                    ->orWhere('tin', preg_replace('/\D/', '', $term) ?: '-')))
                ->with('senderIds', 'recommendedBy', 'decidedBy', 'owner.user')
                ->orderByRaw("case when status in ('submitted','in_review') then 0 else 1 end")
                ->orderBy('submitted_at')
                ->latest()
                ->paginate(25)
        );
    }

    public function show(Business $business): JsonResponse
    {
        $business->load('senderIds', 'recommendedBy', 'decidedBy', 'owner.user');

        return response()->json([
            'business' => new BusinessResource($business),
            'checklist' => $this->kyc->checklist($business),
            'documents' => DocumentResource::collection($business->documents()->with('uploader')->latest()->get()),
            'members' => MemberResource::collection($business->members()->with('user')->get()),
            'sender_ids' => SenderIdResource::collection($business->senderIds),
            'duplicates' => array_map(fn ($d) => [
                'id' => $d['business']->id,
                'code' => $d['business']->code,
                'name' => $d['business']->displayName(),
                'status' => $d['business']->status->value,
                'matched_on' => $d['matched_on'],
            ], $this->kyc->duplicatesOf($business)),
        ]);
    }

    public function recommend(Request $request, Business $business): BusinessResource
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        return new BusinessResource($this->kyc->recommend($business, $data['decision'], $data['notes'] ?? null, $request->user())->load('recommendedBy'));
    }

    public function decide(Request $request, Business $business): BusinessResource
    {
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        return new BusinessResource($this->kyc->decide($business, $data['decision'], $data['reason'] ?? null, $request->user())->load('recommendedBy', 'decidedBy'));
    }

    public function suspend(Request $request, Business $business): BusinessResource
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return new BusinessResource($this->kyc->setSuspended($business, true, $data['reason'], $request->user()));
    }

    public function reinstate(Request $request, Business $business): BusinessResource
    {
        return new BusinessResource($this->kyc->setSuspended($business, false, $request->input('reason'), $request->user()));
    }

    public function reviewDocument(Request $request, Business $business, BusinessDocument $document): DocumentResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(DocumentStatus::class)],
            'notes' => ['nullable', 'string', 'max:1000', 'required_if:status,rejected'],
        ]);

        return new DocumentResource($this->kyc->reviewDocument($document, DocumentStatus::from($data['status']), $data['notes'] ?? null, $request->user()));
    }

    public function downloadDocument(Business $business, BusinessDocument $document): StreamedResponse
    {
        return Storage::disk($document->disk)->download($document->path, $document->original_name);
    }

    public function senderIdStatus(Request $request, Business $business, SmsSenderId $senderId): SenderIdResource
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(SenderIdStatus::class)],
            'reason' => ['nullable', 'string', 'max:1000', 'required_if:status,rejected'],
        ]);

        return new SenderIdResource($this->senderIds->setStatus($senderId, SenderIdStatus::from($data['status']), $data['reason'] ?? null, $request->user()));
    }

    /**
     * Ask the business to fix something before approval. Does not change status —
     * just emails and SMSes the owner and leaves an audit trail.
     */
    public function requestChanges(Request $request, Business $business, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $business->loadMissing('owner.user');
        $owner = $business->owner?->user;

        $url = rtrim((string) config('nguzopay.frontend_url'), '/')."/businesses/{$business->id}";

        if ($owner?->email) {
            $owner->notify(new ChangesRequested($business->displayName(), $data['message'], $url));
        }
        if ($owner?->phone) {
            SendSms::dispatch(
                (string) config('nguzopay.sms.default_sender_id'),
                [$owner->phone],
                "NguzoPay: changes needed for {$business->displayName()}. ".Str::limit($data['message'], 100).' '.$url,
                'business.changes_requested',
            );
        }

        $audit->record('business.changes_requested', $business, [
            'message' => $data['message'],
            'delivered' => array_values(array_filter([$owner?->email ? 'email' : null, $owner?->phone ? 'sms' : null])),
        ], actor: $request->user());

        return response()->json([
            'business' => new BusinessResource($business),
            'delivered' => [
                'email' => (bool) $owner?->email,
                'sms' => (bool) $owner?->phone,
            ],
        ]);
    }

    /**
     * Permanently delete a business and every row that depends on it (members, documents,
     * API keys, payments, settlements, payouts…). DB cascades handle the dependents; soft
     * deletes on Business are bypassed with forceDelete(). Admin confirms by typing the
     * merchant code and a reason.
     */
    public function destroy(Request $request, Business $business, AuditLogger $audit, StepUp $stepUp): JsonResponse
    {
        $data = $request->validate([
            'merchant_code' => ['required', 'string'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        if (! hash_equals((string) $business->code, trim($data['merchant_code']))) {
            throw ValidationException::withMessages(['merchant_code' => "Type the merchant code ({$business->code}) to confirm."]);
        }

        $stepUp->confirm($request, $request->user(), 'admin.business.delete');

        $snapshot = [
            'id' => $business->id,
            'merchant_code' => $business->code,
            'legal_name' => $business->legal_name,
            'trading_name' => $business->trading_name,
            'status' => $business->status->value,
            'reason' => $data['reason'],
        ];

        DB::transaction(function () use ($business) {
            $business->forceDelete();
        });

        $audit->record('business.deleted', null, $snapshot, actor: $request->user());

        return response()->json(['deleted' => true, 'id' => $snapshot['id']]);
    }
}
