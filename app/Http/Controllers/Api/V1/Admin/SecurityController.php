<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Collections\Models\InboundEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\StepUp;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Platform\Models\AuditLog;
use App\Domain\Platform\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SecurityController
{
    public function index(Request $request, AuditLogger $audit): JsonResponse
    {
        $since = now()->subDay();
        $failed = AuditLog::whereIn('action', ['auth.login_failed', 'auth.step_up_failed'])->where('created_at', '>=', $since);
        $counts = (clone $failed)->whereNotNull('user_id')->selectRaw('user_id, count(*) as failures')->groupBy('user_id');
        $recent = AuditLog::where('created_at', '>=', now()->subHour());
        $networks = (clone $recent)->where('action', 'auth.registered')->whereNotNull('ip_address')
            ->groupBy('ip_address')->havingRaw('count(*) >= ?', [config('nguzopay.security.burst')])->select('ip_address');
        $clusters = (clone $recent)->where('action', 'auth.registered')->whereIn('ip_address', $networks)->select('user_id');
        $bursts = (clone $recent)->whereIn('action', ['payout.requested', 'beneficiary.created', 'beneficiary.account_changed', 'platform_admin.granted'])
            ->groupBy('user_id')->havingRaw('count(*) >= ?', [config('nguzopay.security.burst')])->select('user_id');
        $users = User::query()->leftJoinSub($counts, 'f', 'users.id', '=', 'f.user_id')
            ->where(function ($q) use ($clusters, $bursts) {
                $q->whereIn('users.id', $clusters)->orWhereIn('users.id', $bursts)->orWhereNotNull('users.suspended_at')->orWhere('f.failures', '>=', config('nguzopay.security.alert_failures'))
                    ->orWhereRaw('lower(users.name) in (?, ?, ?, ?, ?)', ['cc probe', 'cc admin', 'admin test', 'admin probe', 'cc audit'])
                    ->orWhereHas('businesses', fn ($b) => $b->where(fn ($n) => $n->whereRaw("lower(legal_name) = 'cc audit payout'")->orWhereRaw("lower(trading_name) = 'cc audit payout'")))
                    ->orWhere(fn ($q) => $q->where('users.email', 'like', '%@nguzo.co.tz')->whereNull('users.email_verified_at'));
            })
            ->select(['users.id', 'users.name', 'users.email', 'users.suspended_at', 'users.is_platform_admin', 'users.created_at', 'users.last_login_at', 'users.email_verified_at', 'users.phone_verified_at', 'users.two_factor_enabled', 'f.failures'])
            ->selectSub((clone $clusters)->whereColumn('user_id', 'users.id')->select(DB::raw('count(*)')), 'cluster_count')
            ->selectSub((clone $bursts)->whereColumn('user_id', 'users.id')->select(DB::raw('count(*)')), 'change_count')
            ->withCount(['tokens as sessions' => fn ($q) => $q->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))])
            ->orderByRaw('coalesce(f.failures, 0) desc')->orderBy('users.id')->limit(100)->get();
        $audit->record('security.viewed');

        return response()->json([
            'accounts' => $users->map(fn ($u) => $u->toArray() + ['score' => min(100, (int) $u->failures * config('nguzopay.security.failure_weight') + ($u->sessions > 3 ? 20 : 0) + ($u->cluster_count ? 15 : 0) + ($u->change_count ? 30 : 0))]),
            'failed' => $failed->count(),
            'paused' => (bool) DB::table('security_controls')->where('name', 'payout_pause')->value('enabled'),
            'events' => InboundEvent::whereIn('status', ['needs_review', 'rejected', 'unmatched'])->latest('id')->limit(20)->get(['id', 'provider', 'status', 'created_at']),
            'payouts' => Payout::where('status', 'requested')->latest()->limit(20)->get(['reference', 'amount', 'created_at']),
            'activity' => AuditLog::where(fn ($q) => $q->where('action', 'like', 'security.%')->orWhere('action', 'like', 'platform%')->orWhere('action', 'like', 'admin.%'))
                ->where('action', '!=', 'security.viewed')->latest('id')->limit(25)->get(['action', 'user_id', 'subject_id', 'created_at']),
        ]);
    }

    public function control(Request $request, StepUp $step, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:pause,resume,suspend,restore,revoke'],
            'user_id' => ['required_unless:action,pause,resume', 'nullable', 'ulid'],
            'reason' => ['required', 'string', 'min:8', 'max:300'],
        ]);
        $actor = $request->user();
        abort_if(! $step->method($actor), 403);
        $step->confirm($request, $actor, 'security.'.$data['action']);
        DB::transaction(function () use ($actor, $data, $audit) {
            $action = $data['action'];
            $target = null;
            if (in_array($action, ['pause', 'resume'], true)) {
                DB::table('security_controls')->where('name', 'payout_pause')->lockForUpdate()->firstOrFail();
                DB::table('security_controls')->where('name', 'payout_pause')->update(['enabled' => $action === 'pause']);
            } else {
                $target = User::lockForUpdate()->findOrFail($data['user_id']);
                abort_if($actor->is($target) || ($target->is_platform_admin && $action !== 'revoke'), 403);
                if ($action !== 'revoke') {
                    $target->forceFill(['suspended_at' => $action === 'suspend' ? now() : null])->save();
                }
                $audit->record('security.session_snapshot', $target, ['sessions' => $target->tokens()->get(['id', 'created_at', 'last_used_at', 'expires_at'])->toArray()]);
                $target->revokeAccess();
            }
            $audit->record('security.'.$action, $target, ['reason' => $data['reason']]);
        });

        return response()->json(['ok' => true]);
    }
}
