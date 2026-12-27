<?php

use App\Domain\Billing\Services\FeeStatementService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use App\Domain\Collections\Models\SuspenseItem;
use App\Domain\Collections\Notifications\SuspenseAgeing;
use App\Domain\Collections\Services\PaymentIntentService;
use App\Domain\Collections\Services\PaymentReconciler;
use App\Domain\Collections\Services\SettlementService;
use App\Domain\Developers\Jobs\DeliverWebhook;
use App\Domain\Developers\Models\ApiRequestLog;
use App\Domain\Developers\Models\WebhookDelivery;
use App\Domain\Developers\Models\WebhookEvent;
use App\Domain\Identity\Models\User;
use App\Domain\Payouts\Models\Payout;
use App\Domain\Payouts\Services\PayoutService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;

Artisan::command('nguzopay:payments:reconcile', function (PaymentReconciler $reconciler, PaymentIntentService $intents) {
    $result = $reconciler->run();
    $expired = $intents->expireStale();
    $this->info("Replayed {$result['replayed']}, settled {$result['settled']} from provider status, expired {$expired}.");
})->purpose('Recover ambiguous sends, settle payments from provider status, then expire the rest');

Artisan::command('nguzopay:settlements:close {--date= : Settlement date (YYYY-MM-DD), default today}', function (SettlementService $settlements) {
    $date = $this->option('date')
        ? CarbonImmutable::parse($this->option('date'), config('nguzopay.settlement.timezone'))
        : null;
    $created = $settlements->close($date);
    $this->info($created->count().' settlement(s) created, net '.number_format($created->sum('net_amount')).' TZS.');
})->purpose('Close the T+0 settlement for every business (D-016)');

$checkRailPayouts = function (PayoutService $payouts) {
    // Payouts sent through a rail (Azampay, Snippe) still waiting: settle them from the rail's status endpoint.
    // Snippe payouts without a reference (unclear send) are asked again with the same Idempotency-Key.
    $done = 0;
    Payout::whereIn('rail', ['azampay', 'snippe', 'selcom'])->where('status', 'processing')
        ->where(fn ($q) => $q->whereNotNull('provider_reference')->orWhereIn('rail', ['snippe', 'selcom']))
        ->where('rail_sent_at', '<', now()->subMinutes(2))->orderBy('rail_sent_at')->limit(200)->get()
        ->each(function (Payout $payout) use ($payouts, &$done) {
            try {
                $done += $payouts->confirmFromRail($payout) ? 1 : 0;
            } catch (Throwable $e) {
                report($e); // one bad answer must not stop the others
            }
        });
    $this->info("Settled {$done} rail payout(s) from status.");
};
Artisan::command('nguzopay:payouts:check-rails', $checkRailPayouts)->purpose('Confirm Azampay and Snippe payouts from their status endpoints');
Artisan::command('nguzopay:payouts:check-azampay', $checkRailPayouts)->purpose('Old name of nguzopay:payouts:check-rails');

Artisan::command('nguzopay:webhooks:retry', function () {
    // Deliveries due for another attempt (and any first attempt whose job was lost).
    $due = WebhookDelivery::where('status', 'pending')->where('next_attempt_at', '<=', now())
        ->where(fn ($q) => $q->where('attempts', '>', 0)->orWhere('created_at', '<', now()->subMinutes(2)))
        ->orderBy('next_attempt_at')->limit(500)->pluck('id');
    $due->each(fn (string $id) => DeliverWebhook::dispatch($id));
    $this->info("Queued {$due->count()} webhook deliver(ies).");
})->purpose('Retry merchant webhook deliveries that are due (D-038)');

Artisan::command('nguzopay:developers:prune', function () {
    $logs = ApiRequestLog::where('created_at', '<', now()->subDays((int) config('nguzopay.api_logs.retention_days')))->delete();
    $events = WebhookEvent::where('created_at', '<', now()->subDays((int) config('nguzopay.webhooks.event_retention_days')))->delete();
    $this->info("Deleted {$logs} API log row(s) and {$events} webhook event(s).");
})->purpose('Drop old API request logs and webhook events');

Schedule::command('nguzopay:webhooks:retry')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('nguzopay:developers:prune')->dailyAt('02:30')->onOneServer();
Schedule::command('nguzopay:payments:reconcile')->everyMinute()->withoutOverlapping();
Artisan::command('nguzopay:fees:statements {--month= : YYYY-MM, default last month}', function (FeeStatementService $statements) {
    $month = $this->option('month') ? CarbonImmutable::createFromFormat('!Y-m', $this->option('month'), config('nguzopay.settlement.timezone')) : null;
    $issued = $statements->close($month);
    $this->info($issued->count().' fee statement(s) issued, TZS '.number_format($issued->sum('total')).'.');
})->purpose("Monthly statements of NguzoPay's fees on businesses' own provider accounts (D-043)");
Schedule::command('nguzopay:fees:statements')->monthlyOn(1, '03:00')->withoutOverlapping()->onOneServer();
Artisan::command('nguzopay:fees:remind', function (FeeStatementService $statements) {
    $this->info($statements->remind().' bill reminder(s) sent.');
})->purpose('Remind businesses whose monthly bill is due today and still open (D-045)');
Schedule::command('nguzopay:fees:remind')->dailyAt('08:00')->withoutOverlapping()->onOneServer();

Artisan::command('nguzopay:suspense:remind', function () {
    $days = (int) config('nguzopay.suspense.alert_days', 2);
    $items = SuspenseItem::where('status', '!=', 'resolved')->where('received_at', '<', now()->subDays($days))->orderBy('received_at')->get();
    if ($items->isEmpty()) {
        $this->info('No old suspense items.');

        return;
    }
    $admins = User::where('is_platform_admin', true)->whereNotNull('email')->get();
    Notification::send($admins, new SuspenseAgeing(
        $items->map(fn (SuspenseItem $s) => ['reference' => $s->reference, 'kind' => SuspenseItem::KINDS[$s->kind] ?? $s->kind, 'amount' => $s->amount, 'age_days' => $s->ageDays()])->all(),
        (int) $items->where('holds_money', true)->sum('amount'),
        $days,
    ));
    $this->info("{$items->count()} old suspense item(s); {$admins->count()} admin(s) told.");
})->purpose('Email NGUZO admins about suspense items open longer than SUSPENSE_ALERT_DAYS (D-049)');
Schedule::command('nguzopay:suspense:remind')->dailyAt('08:30')->timezone((string) config('nguzopay.settlement.timezone'))->withoutOverlapping()->onOneServer();

Schedule::command('nguzopay:payouts:check-rails')->everyFiveMinutes()->withoutOverlapping()->onOneServer();
Schedule::command('nguzopay:settlements:close')
    ->dailyAt((string) config('nguzopay.settlement.cutoff'))
    ->timezone((string) config('nguzopay.settlement.timezone'))
    ->withoutOverlapping()->onOneServer();
