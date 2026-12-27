<?php

namespace App\Providers;

use App\Domain\Billing\Enums\InvoiceStatus;
use App\Domain\Billing\Models\FeeStatement;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Services\FeeStatementService;
use App\Domain\Business\Models\Business;
use App\Domain\Business\Policies\BusinessPolicy;
use App\Domain\Developers\Webhooks\WebhookTriggers;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\MerchantSecurityNotice;
use App\Domain\Identity\Support\PhoneNumber;
use App\Domain\Notifications\Sms\DarSmsSender;
use App\Domain\Notifications\Sms\LogSmsSender;
use App\Domain\Notifications\Sms\SmsSender;
use App\Domain\Platform\Models\AuditLog;
use App\Domain\Platform\Vault\EnvKeyProvider;
use App\Domain\Platform\Vault\KeyProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SmsSender::class, function () {
            return match (config('nguzopay.sms.driver')) {
                'darsms' => new DarSmsSender(
                    config('nguzopay.sms.darsms.base_url'),
                    config('nguzopay.sms.darsms.api_key'),
                    (int) config('nguzopay.sms.darsms.timeout'),
                    (string) config('nguzopay.sms.darsms.auth'),
                ),
                default => new LogSmsSender,
            };
        });

        $this->app->singleton(KeyProvider::class, fn () => new EnvKeyProvider(
            config('nguzopay.vault.active_key'),
            config('nguzopay.vault.keys'),
        ));
    }

    private static function authBucket(Request $request): string
    {
        $identity = match (true) {
            $request->routeIs('v1.auth.otp.*', 'v1.me.phone.*') => $request->input('phone'),
            $request->routeIs('v1.auth.two-factor') => $request->input('challenge'),
            $request->routeIs('v1.auth.oauth.exchange') => $request->input('code'),
            default => $request->input('email'),
        };
        $value = is_string($identity) ? trim($identity) : '';
        if ($request->routeIs('v1.auth.otp.*', 'v1.me.phone.*')) {
            $value = PhoneNumber::tryNormalize($value) ?? $value;
        }

        return hash('sha256', strtolower($value ?: (string) $request->ip()));
    }

    public function boot(): void
    {
        AuditLog::created(function ($log) {
            if (! $log->business_id || ! in_array($log->action, [
                'beneficiary.created', 'beneficiary.account_changed', 'beneficiary.archived', 'beneficiary.restored',
                'beneficiaries.imported', 'settlement_account.changed', 'settlement_account.set', 'payout.requested',
            ], true)) {
                return;
            }
            $owner = $log->business?->owner?->user;
            if ($owner?->email && $owner->email_verified_at && ! $owner->suspended_at) {
                $owner->notify(new MerchantSecurityNotice($log->action, $log->business_id));
            }
        });

        // A NguzoPay bill paid online closes itself once its invoice is paid (D-045).
        Invoice::updated(function (Invoice $invoice) {
            if ($invoice->wasChanged('status') && $invoice->status === InvoiceStatus::Paid && FeeStatement::where('invoice_id', $invoice->id)->exists()) {
                DB::afterCommit(fn () => app(FeeStatementService::class)->paidByInvoice($invoice->fresh()));
            }
        });

        // Status changes that notify merchants' webhook endpoints (D-038).
        WebhookTriggers::register();

        // Catch N+1 queries and silently dropped attributes outside production.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());
        Gate::policy(Business::class, BusinessPolicy::class);

        ResetPassword::createUrlUsing(fn (User $user, string $token) => config('nguzopay.frontend_url')
            .'/reset-password?token='.$token.'&email='.urlencode($user->email));

        VerifyEmail::createUrlUsing(fn (User $user) => URL::temporarySignedRoute(
            'v1.auth.verification.verify',
            now()->addHours(24),
            ['id' => $user->getKey(), 'hash' => sha1($user->email)],
        ));

        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('ip:'.$request->ip()),
            Limit::perHour(80)->by('network:'.$request->ip()),
            Limit::perMinutes(15, 25)->by('device:'.hash('sha256', $request->ip().'|'.$request->userAgent())),
            Limit::perMinute(5)->by('id:'.self::authBucket($request)),
            Limit::perHour(20)->by('repeated:'.self::authBucket($request)),
        ]);

        // Outgoing SMS jobs stay below DarSMS's 180 requests/min per API key.
        // Step-up SMS codes go to the signed-in user's own phone: limit per user, not per input.
        RateLimiter::for('step-up-code', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('user:'.$request->user()?->getKey()),
            Limit::perHour(10)->by('ip:'.$request->ip()),
        ]);

        // Portal sessions end after a quiet spell, not only at their fixed expiry (D-035).
        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $isValid): bool {
            $idle = (int) config('nguzopay.auth.idle_timeout_minutes');

            return $isValid && ($idle <= 0 || ! $token->last_used_at || $token->last_used_at->gt(now()->subMinutes($idle)));
        });

        RateLimiter::for('darsms', fn () => Limit::perMinute(150));

        // Merchant staff resending receipts/invoices by SMS (each one costs money).
        RateLimiter::for('sms-send', fn (Request $request) => [
            Limit::perMinute(10)->by('user:'.$request->user()?->getKey()),
            Limit::perHour(200)->by('user:'.$request->user()?->getKey()),
        ]);

        // Provider callbacks: generous, but bounded per source IP.
        // Merchant API: per key (falls back to IP for a missing or bad key).
        RateLimiter::for('merchant-api', fn (Request $request) => Limit::perMinute(120)->by('key:'.substr(hash('sha256', (string) $request->bearerToken()), 0, 16).':'.$request->ip()));

        RateLimiter::for('webhooks', fn (Request $request) => Limit::perMinute(600)->by('ip:'.$request->ip()));

        // SMS costs money and can be abused to spam numbers: 3 per 10 min per number, 10/hour per IP.
        RateLimiter::for('otp', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('phone:'.self::authBucket($request)),
            Limit::perHour(10)->by('ip:'.$request->ip()),
        ]);

        // Resending a two-step code: 3 per 10 min per sign-in attempt, 10/hour per IP.
        RateLimiter::for('two-factor-resend', fn (Request $request) => [
            Limit::perMinutes(10, 3)->by('challenge:'.hash('sha256', (string) $request->input('challenge'))),
            Limit::perHour(10)->by('ip:'.$request->ip()),
        ]);
    }
}
