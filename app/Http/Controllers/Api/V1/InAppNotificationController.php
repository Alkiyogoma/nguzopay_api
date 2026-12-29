<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Platform\Models\InAppNotification;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Bell inbox for the signed-in user. `audience` chooses which hat they wear:
 * "user" is their merchant portal inbox, "admin" is the NGUZO back-office inbox
 * (only platform admins see any rows there — a non-admin always sees an empty list).
 */
class InAppNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $audience = $this->audience($request);
        $query = InAppNotification::where('user_id', $request->user()->id)->where('audience', $audience);

        return response()->json([
            'data' => $query->orderByDesc('created_at')->limit(30)->get()->map(fn (InAppNotification $n) => $n->toPortal()),
            'unread' => (clone $query)->whereNull('read_at')->count(),
        ]);
    }

    public function read(Request $request, InAppNotification $notification): JsonResponse
    {
        abort_unless($notification->user_id === $request->user()->id, 404);
        $notification->forceFill(['read_at' => $notification->read_at ?? now()])->save();

        return response()->json(['data' => $notification->toPortal()]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $audience = $this->audience($request);
        InAppNotification::where('user_id', $request->user()->id)
            ->where('audience', $audience)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['unread' => 0]]);
    }

    private function audience(Request $request): string
    {
        $audience = $request->validate(['audience' => ['nullable', Rule::in(['user', 'admin'])]])['audience'] ?? 'user';
        if ($audience === 'admin') {
            abort_unless($request->user()?->is_platform_admin, 403, 'NguzoPay admins only.');
        }

        return $audience;
    }
}
