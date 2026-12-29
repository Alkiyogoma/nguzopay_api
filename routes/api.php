<?php

use App\Http\Controllers\Api\V1\Admin;
use App\Http\Controllers\Api\V1\ApiKeyController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationController;
use App\Http\Controllers\Api\V1\Auth\OtpAuthController;
use App\Http\Controllers\Api\V1\Auth\PasswordAuthController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\SocialAuthController;
use App\Http\Controllers\Api\V1\BillerController;
use App\Http\Controllers\Api\V1\BusinessAuditController;
use App\Http\Controllers\Api\V1\BusinessController;
use App\Http\Controllers\Api\V1\Collections;
use App\Http\Controllers\Api\V1\DeveloperController;
use App\Http\Controllers\Api\V1\DisbursementCallbackController;
use App\Http\Controllers\Api\V1\GoFreshPayCardReturnController;
use App\Http\Controllers\Api\V1\KycController;
use App\Http\Controllers\Api\V1\Merchant\MerchantApiController;
use App\Http\Controllers\Api\V1\MetaController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PricingController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\PublicDocumentController;
use App\Http\Controllers\Api\V1\SelcomPayoutWebhookController;
use App\Http\Controllers\Api\V1\SnippePayoutWebhookController;
use App\Http\Controllers\Api\V1\StaffController;
use App\Http\Controllers\Api\V1\InAppNotificationController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\WebhookController;
use App\Http\Middleware\EnsureActiveAccount;
use Illuminate\Support\Facades\Route;

/*
| Portal API (/api/v1). Portal users authenticate with Sanctum Bearer tokens.
| Merchant systems use API keys (np_sk_…, optional HMAC request signing, D-039) on /merchant.
*/
Route::prefix('v1')->name('v1.')->group(function () {
    Route::get('meta', MetaController::class)->name('meta');

    // ── Public documents: what a printed invoice's or receipt's QR code opens (no sign-in) ──
    Route::prefix('public')->name('public.')->middleware('throttle:60,1')->group(function () {
        Route::get('invoices/{token}', [PublicDocumentController::class, 'invoice'])->where('token', '[A-Za-z0-9]{32,40}')->name('invoices.show');
        Route::get('receipts/{token}', [PublicDocumentController::class, 'receipt'])->where('token', '[A-Za-z0-9]{32,40}')->name('receipts.show');
        // The payer pays from a bank account with their one-time code (D-032). Tight limit: each try debits.
        Route::post('invoices/{token}/bank-payments', [PublicDocumentController::class, 'payInvoiceByBank'])->where('token', '[A-Za-z0-9]{32,40}')
            ->middleware('throttle:5,1')->name('invoices.bank-payments.store');
        Route::get('invoices/{token}/bank-payments/{intent}', [PublicDocumentController::class, 'invoicePayment'])->where('token', '[A-Za-z0-9]{32,40}')->name('invoices.bank-payments.show');

        // Hosted checkout links. Payers open /l/{slug}; on submit a one-off invoice is created.
        Route::get('payment-links/{slug}', [PublicDocumentController::class, 'paymentLink'])->where('slug', '[a-z0-9]{6,20}')->name('payment-links.show');
        Route::post('payment-links/{slug}/invoices', [PublicDocumentController::class, 'payPaymentLink'])->where('slug', '[a-z0-9]{6,20}')->middleware('throttle:20,1')->name('payment-links.invoices.store');
    });

    // ── Merchant API (D-028): "Authorization: Bearer np_sk_…", scoped per route ──
    Route::prefix('merchant')->name('merchant.')->middleware(['api.log', 'throttle:merchant-api'])->controller(MerchantApiController::class)->group(function () {
        Route::get('balance', 'balance')->middleware('api.key:balance:read')->name('balance');
        Route::get('payments', 'payments')->middleware('api.key:payments:read')->name('payments.index');
        Route::get('payments/{id}', 'payment')->middleware('api.key:payments:read')->name('payments.show');
        Route::post('payment-requests', 'requestPayment')->middleware('api.key:payments:write')->name('payment-requests.store');
        Route::post('payment-requests/bank', 'requestBankPayment')->middleware('api.key:payments:write')->name('payment-requests.bank');
        Route::get('payment-requests/{id}', 'paymentRequest')->middleware('api.key:payments:read')->name('payment-requests.show');
        Route::get('customers', 'customers')->middleware('api.key:customers:read')->name('customers.index');
        Route::post('customers', 'createCustomer')->middleware('api.key:customers:write')->name('customers.store');
        Route::get('invoices', 'invoices')->middleware('api.key:invoices:read')->name('invoices.index');
        Route::post('invoices', 'createInvoice')->middleware('api.key:invoices:write')->name('invoices.store');
        Route::get('invoices/{id}', 'invoice')->middleware('api.key:invoices:read')->name('invoices.show');
        // Sandbox only: finish a test (mock) payment request as the payer would.
        Route::post('payment-requests/{id}/simulate', 'simulate')->middleware('api.key:sandbox:simulate')->name('payment-requests.simulate');
    });

    // ── Authentication ───────────────────────────────────────────────
    Route::prefix('auth')->name('auth.')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('register', [PasswordAuthController::class, 'register'])->name('register');
            Route::post('login', [PasswordAuthController::class, 'login'])->name('login');
            Route::post('forgot-password', [PasswordResetController::class, 'forgot'])->name('password.forgot');
            Route::post('reset-password', [PasswordResetController::class, 'reset'])->name('password.reset');
            Route::post('two-factor', [OtpAuthController::class, 'twoFactor'])->name('two-factor');
            Route::post('otp/verify', [OtpAuthController::class, 'verify'])->name('otp.verify');
            Route::post('oauth/exchange', [SocialAuthController::class, 'exchange'])->name('oauth.exchange');
        });

        Route::post('otp/request', [OtpAuthController::class, 'request'])->middleware('throttle:otp')->name('otp.request');
        Route::post('two-factor/resend', [OtpAuthController::class, 'resendTwoFactor'])->middleware('throttle:two-factor-resend')->name('two-factor.resend');

        Route::get('oauth/{provider}/redirect', [SocialAuthController::class, 'redirect'])
            ->whereIn('provider', ['google', 'github'])->name('oauth.redirect');
        Route::get('oauth/{provider}/callback', [SocialAuthController::class, 'callback'])
            ->whereIn('provider', ['google', 'github'])->name('oauth.callback');

        Route::get('email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
            ->middleware(['signed', 'throttle:6,1'])->name('verification.verify');

        Route::middleware(['auth:sanctum', EnsureActiveAccount::class])->group(function () {
            Route::post('logout', [PasswordAuthController::class, 'logout'])->name('logout');
            Route::post('logout-all', [PasswordAuthController::class, 'logoutEverywhere'])->name('logout-all');
            Route::post('email/verification-notification', [EmailVerificationController::class, 'resend'])
                ->middleware('throttle:6,1')->name('verification.send');
            Route::post('oauth/{provider}/link', [SocialAuthController::class, 'linkUrl'])
                ->whereIn('provider', ['google', 'github'])->name('oauth.link');
        });
    });

    // Provider callbacks (signature-verified, no user session).
    Route::post('webhooks/{provider}', WebhookController::class)
        ->whereIn('provider', ['mock', 'snippe', 'azampay', 'selcom', 'gofreshpay', 'gofreshpay_card'])->middleware('throttle:webhooks')->name('webhooks');
    // A business's own provider account (D-043): the token picks the account and its webhook secret.
    Route::post('webhooks/{provider}/{token}', WebhookController::class)
        ->whereIn('provider', ['snippe', 'azampay', 'selcom', 'gofreshpay', 'gofreshpay_card'])->where('token', '[a-z0-9]{40}')->middleware('throttle:webhooks')->name('webhooks.own');

    // GoFreshPay hosted-checkout return URL (D-050). The payer lands here after card auth; the webhook
    // is the source of truth — this is informational only and redirects to the portal receipt page.
    Route::get('webhooks/gofreshpay_card/return', GoFreshPayCardReturnController::class)
        ->middleware('throttle:webhooks')->name('webhooks.gofreshpay_card.return');

    // Azampay disbursement callback (unsigned; payouts settle from Azampay's status endpoint, D-033).
    Route::post('webhooks/azampay-disburse', DisbursementCallbackController::class)->middleware('throttle:webhooks')->name('webhooks.azampay-disburse');

    // Snippe payout events (signed like collections; the payout settles from Snippe's status endpoint, D-042).
    Route::post('webhooks/snippe-payouts', SnippePayoutWebhookController::class)->middleware('throttle:webhooks')->name('webhooks.snippe-payouts');
    Route::post('webhooks/snippe-payouts/{token}', SnippePayoutWebhookController::class)->where('token', '[a-z0-9]{40}')->middleware('throttle:webhooks')->name('webhooks.snippe-payouts.own');

    // Selcom payout events (unsigned; payouts settle from Selcom's status endpoint, P3).
    Route::post('webhooks/selcom-payouts', SelcomPayoutWebhookController::class)->middleware('throttle:webhooks')->name('webhooks.selcom-payouts');
    Route::post('webhooks/selcom-payouts/{token}', SelcomPayoutWebhookController::class)->where('token', '[a-z0-9]{40}')->middleware('throttle:webhooks')->name('webhooks.selcom-payouts.own');

    // Bank billers (CRDB standard bills). One URL serves verification and payment;
    // /verify and /payment are aliases for banks that want two URLs.
    Route::prefix('billers/crdb')->name('billers.crdb')->middleware(['biller.log:crdb', 'biller.source:crdb', 'throttle:webhooks'])->group(function () {
        Route::post('/', [BillerController::class, 'crdb']);
        Route::post('verify', [BillerController::class, 'crdb'])->name('.verify');
        Route::post('payment', [BillerController::class, 'crdb'])->name('.payment');
    });

    // Bank billers (NMB Biller Standard Integration API): its own credentials and format.
    Route::prefix('billers/nmb')->name('billers.nmb')->middleware(['biller.log:nmb', 'biller.source:nmb', 'nmb.token', 'throttle:webhooks'])->group(function () {
        Route::post('/', [BillerController::class, 'nmb']);
        Route::post('inquiry', [BillerController::class, 'nmb'])->name('.inquiry');
        Route::post('payment-notification', [BillerController::class, 'nmb'])->name('.payment');
    });

    // Azampay Bill Pay: Azampay pays NguzoPay control numbers (HS256 JWT + Data hash).
    Route::prefix('billers/azampay')->name('billers.azampay')->middleware(['biller.log:azampay', 'biller.source:azampay_billpay', 'azampay.billpay', 'throttle:webhooks'])->group(function () {
        Route::post('name-lookup', [BillerController::class, 'azampayNameLookup'])->name('.name-lookup');
        Route::post('payment', [BillerController::class, 'azampayPayment'])->name('.payment');
        Route::post('status-check', [BillerController::class, 'azampayStatusCheck'])->name('.status-check');
    });

    // Public invitation preview (the invite page shows it before sign-in).
    Route::get('invitations/{token}', [StaffController::class, 'preview'])->middleware('throttle:30,1')->name('invitations.preview');

    Route::middleware(['auth:sanctum', EnsureActiveAccount::class])->group(function () {
        // ── Profile ──────────────────────────────────────────────────
        Route::prefix('me')->name('me.')->controller(ProfileController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::patch('/', 'update')->name('update');
            Route::put('password', 'password')->name('password');
            Route::post('phone', 'requestPhone')->middleware('throttle:otp')->name('phone.request');
            Route::post('phone/verify', 'verifyPhone')->middleware('throttle:auth')->name('phone.verify');
            Route::put('two-factor', 'twoFactor')->name('two-factor');
            Route::post('step-up/code', 'stepUpCode')->middleware('throttle:step-up-code')->name('step-up.code');
            Route::delete('social/{provider}', 'unlink')->whereIn('provider', ['google', 'github'])->name('social.unlink');
            Route::get('sessions', 'sessions')->name('sessions');
            Route::delete('sessions/{token}', 'revokeSession')->whereNumber('token')->name('sessions.revoke');
        });

        Route::post('invitations/{token}/accept', [StaffController::class, 'accept'])->name('invitations.accept');

        // ── Support tickets (merchant-facing). Staff answer them from the admin back-office. ─────
        Route::get('support/tickets', [SupportController::class, 'index'])->name('support.tickets.index');
        Route::post('support/tickets', [SupportController::class, 'store'])->middleware('throttle:10,60')->name('support.tickets.store');

        // ── Bell notifications (user portal + admin back-office). ──
        Route::get('notifications/inbox', [InAppNotificationController::class, 'index'])->name('notifications.inbox.index');
        Route::post('notifications/inbox/read-all', [InAppNotificationController::class, 'readAll'])->name('notifications.inbox.read-all');
        Route::post('notifications/inbox/{notification}/read', [InAppNotificationController::class, 'read'])->name('notifications.inbox.read');

        // ── Businesses ───────────────────────────────────────────────
        Route::get('businesses', [BusinessController::class, 'index'])->name('businesses.index');
        Route::post('businesses', [BusinessController::class, 'store'])->middleware('throttle:10,60')->name('businesses.store');

        Route::prefix('businesses/{business}')->name('businesses.')->scopeBindings()->group(function () {
            Route::get('/', [BusinessController::class, 'show'])->name('show');
            Route::patch('/', [BusinessController::class, 'update'])->name('update');
            Route::post('logo', [BusinessController::class, 'logo'])->name('logo');

            Route::get('kyc', [KycController::class, 'overview'])->name('kyc');
            Route::post('kyc/documents', [KycController::class, 'upload'])->name('kyc.documents.store');
            Route::get('kyc/documents/{document}', [KycController::class, 'download'])->name('kyc.documents.download');
            Route::delete('kyc/documents/{document}', [KycController::class, 'destroy'])->name('kyc.documents.destroy');
            Route::post('kyc/submit', [KycController::class, 'submit'])->middleware('two-factor')->name('kyc.submit');
            Route::post('sender-id', [KycController::class, 'requestSenderId'])->name('sender-id');

            Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
            Route::patch('staff/{member}', [StaffController::class, 'update'])->name('staff.update');
            Route::delete('staff/{member}', [StaffController::class, 'destroy'])->name('staff.destroy');
            Route::get('invitations', [StaffController::class, 'invitations'])->name('invitations.index');
            Route::post('invitations', [StaffController::class, 'invite'])->name('invitations.store');
            Route::delete('invitations/{invitation}', [StaffController::class, 'revoke'])->name('invitations.revoke');

            Route::get('audit-logs', BusinessAuditController::class)->name('audit');

            // ── Collections (P1) ──────────────────────────────────────
            Route::get('groups', [Collections\GroupController::class, 'index'])->name('groups.index');
            Route::post('groups', [Collections\GroupController::class, 'store'])->name('groups.store');
            Route::patch('groups/{group}', [Collections\GroupController::class, 'update'])->name('groups.update');
            Route::delete('groups/{group}', [Collections\GroupController::class, 'destroy'])->name('groups.destroy');
            Route::post('customers/move-group', [Collections\GroupController::class, 'move'])->name('customers.move-group');

            Route::get('customers', [Collections\CustomerController::class, 'index'])->name('customers.index');
            Route::post('customers', [Collections\CustomerController::class, 'store'])->name('customers.store');
            Route::get('customers/{customer}', [Collections\CustomerController::class, 'show'])->name('customers.show');
            Route::patch('customers/{customer}', [Collections\CustomerController::class, 'update'])->name('customers.update');

            Route::get('invoices', [Collections\InvoiceController::class, 'index'])->name('invoices.index');
            Route::post('invoices', [Collections\InvoiceController::class, 'store'])->name('invoices.store');
            Route::post('invoices/bulk', [Collections\InvoiceController::class, 'bulk'])->middleware('throttle:20,1')->name('invoices.bulk');
            Route::get('invoice-batches', [Collections\InvoiceController::class, 'batches'])->name('invoice-batches.index');
            Route::get('invoices/{invoice}', [Collections\InvoiceController::class, 'show'])->name('invoices.show');
            Route::post('invoices/{invoice}/void', [Collections\InvoiceController::class, 'void'])->name('invoices.void');
            Route::post('invoices/{invoice}/apply-credit', [Collections\InvoiceController::class, 'applyCredit'])->name('invoices.apply-credit');

            Route::get('payment-intents', [Collections\PaymentIntentController::class, 'index'])->name('payment-intents.index');
            Route::post('payment-intents', [Collections\PaymentIntentController::class, 'store'])->middleware('throttle:60,1')->name('payment-intents.store');
            Route::post('payment-intents/bank', [Collections\PaymentIntentController::class, 'storeBank'])->middleware('throttle:20,1')->name('payment-intents.bank');
            Route::get('payment-intents/{paymentIntent}', [Collections\PaymentIntentController::class, 'show'])->name('payment-intents.show');
            Route::post('payment-intents/{paymentIntent}/cancel', [Collections\PaymentIntentController::class, 'cancel'])->name('payment-intents.cancel');
            Route::post('payment-intents/{paymentIntent}/retry', [Collections\PaymentIntentController::class, 'retry'])->name('payment-intents.retry');
            Route::post('payment-intents/{paymentIntent}/resend', [Collections\PaymentIntentController::class, 'resend'])->middleware('throttle:6,1')->name('payment-intents.resend');
            Route::post('payment-intents/{paymentIntent}/simulate', [Collections\PaymentIntentController::class, 'simulate'])->name('payment-intents.simulate');

            Route::get('payments', [Collections\PaymentController::class, 'index'])->name('payments.index');
            Route::post('payments', [Collections\PaymentController::class, 'store'])->name('payments.store');
            Route::get('payments/{payment}', [Collections\PaymentController::class, 'show'])->name('payments.show');
            Route::post('payments/{payment}/void', [Collections\PaymentController::class, 'void'])->name('payments.void');
            Route::get('settlements', [Collections\PaymentController::class, 'settlements'])->name('settlements.index');
            Route::get('settlements/{settlement}', [Collections\PaymentController::class, 'settlement'])->name('settlements.show');
            Route::get('balance', [Collections\PaymentController::class, 'balance'])->name('balance');
            Route::get('summary', [Collections\PaymentController::class, 'summary'])->name('summary');
            Route::get('overview', Collections\OverviewController::class)->name('overview');

            // Withdrawals (D-027): requesting moves money, so two-step verification is required.
            Route::get('payouts', [Collections\PayoutController::class, 'index'])->name('payouts.index');
            Route::get('payouts/balance', [Collections\PayoutController::class, 'balance'])->name('payouts.balance');
            Route::get('payouts/settlement-account', [Collections\PayoutController::class, 'settlementAccount'])->name('payouts.settlement-account');
            Route::put('payouts/settlement-account', [Collections\PayoutController::class, 'updateSettlementAccount'])->middleware('two-factor')->name('payouts.settlement-account.update');
            Route::get('payouts/{payout}', [Collections\PayoutController::class, 'show'])->name('payouts.show');
            // Beneficiaries (P3-1, D-050): saved recipients and groups. Changes need two-step verification.
            Route::get('beneficiaries', [Collections\BeneficiaryController::class, 'index'])->name('beneficiaries.index');
            Route::get('beneficiary-groups', [Collections\BeneficiaryController::class, 'groups'])->name('beneficiary-groups.index');
            Route::get('beneficiaries/{beneficiary}', [Collections\BeneficiaryController::class, 'show'])->name('beneficiaries.show');
            Route::middleware('two-factor')->group(function () {
                Route::post('beneficiaries', [Collections\BeneficiaryController::class, 'store'])->middleware('throttle:60,1')->name('beneficiaries.store');
                Route::post('beneficiaries/import', [Collections\BeneficiaryController::class, 'import'])->middleware('throttle:20,1')->name('beneficiaries.import');
                Route::post('beneficiaries/move-group', [Collections\BeneficiaryController::class, 'move'])->name('beneficiaries.move-group');
                Route::post('beneficiaries/name-check', [Collections\BeneficiaryController::class, 'nameCheckMany'])->middleware('throttle:10,1')->name('beneficiaries.name-check-many');
                Route::patch('beneficiaries/{beneficiary}', [Collections\BeneficiaryController::class, 'update'])->name('beneficiaries.update');
                Route::post('beneficiaries/{beneficiary}/name-check', [Collections\BeneficiaryController::class, 'nameCheck'])->middleware('throttle:30,1')->name('beneficiaries.name-check');
                Route::post('beneficiaries/{beneficiary}/archive', [Collections\BeneficiaryController::class, 'archive'])->name('beneficiaries.archive');
                Route::post('beneficiaries/{beneficiary}/restore', [Collections\BeneficiaryController::class, 'restore'])->name('beneficiaries.restore');
                Route::post('beneficiary-groups', [Collections\BeneficiaryController::class, 'storeGroup'])->name('beneficiary-groups.store');
                Route::patch('beneficiary-groups/{beneficiaryGroup}', [Collections\BeneficiaryController::class, 'updateGroup'])->name('beneficiary-groups.update');
                Route::delete('beneficiary-groups/{beneficiaryGroup}', [Collections\BeneficiaryController::class, 'destroyGroup'])->name('beneficiary-groups.destroy');
            });

            // Hosted checkout links (merchant-facing). The public /l/{slug} page is under /public/payment-links.
            Route::get('payment-links', [Collections\PaymentLinkController::class, 'index'])->name('payment-links.index');
            Route::post('payment-links', [Collections\PaymentLinkController::class, 'store'])->name('payment-links.store');
            Route::get('payment-links/{paymentLink}', [Collections\PaymentLinkController::class, 'show'])->name('payment-links.show');
            Route::patch('payment-links/{paymentLink}', [Collections\PaymentLinkController::class, 'update'])->name('payment-links.update');
            Route::post('payment-links/{paymentLink}/pause', [Collections\PaymentLinkController::class, 'pause'])->name('payment-links.pause');
            Route::post('payment-links/{paymentLink}/resume', [Collections\PaymentLinkController::class, 'resume'])->name('payment-links.resume');
            Route::delete('payment-links/{paymentLink}', [Collections\PaymentLinkController::class, 'destroy'])->name('payment-links.destroy');

            // Payment providers (D-043): which ones, and with NguzoPay's or the business's own account.
            Route::get('providers', [Collections\ProviderController::class, 'index'])->name('providers.index');
            Route::put('providers/{provider}', [Collections\ProviderController::class, 'update'])->middleware('throttle:20,1')->name('providers.update');
            Route::post('providers/{provider}/test', [Collections\ProviderController::class, 'test'])->middleware('throttle:10,1')->name('providers.test');
            Route::get('fee-statements', [Collections\ProviderController::class, 'statements'])->name('fee-statements.index');

            Route::middleware('two-factor')->group(function () {
                Route::post('payouts/direct', [Collections\PayoutController::class, 'direct'])->middleware('throttle:20,1')->name('payouts.direct');
                Route::post('payouts', [Collections\PayoutController::class, 'store'])->middleware('throttle:10,1')->name('payouts.store');
                Route::post('payouts/{payout}/cancel', [Collections\PayoutController::class, 'cancel'])->name('payouts.cancel');
            });

            // API keys (D-028).
            Route::get('api-keys', [ApiKeyController::class, 'index'])->name('api-keys.index');
            Route::middleware('two-factor')->group(function () {
                Route::post('api-keys', [ApiKeyController::class, 'store'])->middleware('throttle:10,1')->name('api-keys.store');
                Route::post('api-keys/revoke-all', [ApiKeyController::class, 'revokeAll'])->name('api-keys.revoke-all');
                Route::delete('api-keys/{apiKey}', [ApiKeyController::class, 'destroy'])->name('api-keys.destroy');
                Route::patch('api-keys/{apiKey}', [ApiKeyController::class, 'update'])->name('api-keys.update');
                Route::post('api-keys/{apiKey}/signing-secret', [ApiKeyController::class, 'rollSigningSecret'])->name('api-keys.signing-secret');
            });
            // Developer portal (D-038, D-039): webhooks and API logs, for whoever manages API keys.
            Route::get('webhook-endpoints', [DeveloperController::class, 'endpoints'])->name('webhook-endpoints.index');
            Route::get('webhook-endpoints/{webhookEndpoint}/deliveries', [DeveloperController::class, 'deliveries'])->withoutScopedBindings()->name('webhook-endpoints.deliveries');
            Route::post('webhook-endpoints/{webhookEndpoint}/test', [DeveloperController::class, 'test'])->withoutScopedBindings()->middleware('throttle:10,1')->name('webhook-endpoints.test');
            Route::get('webhook-deliveries/{webhookDelivery}', [DeveloperController::class, 'delivery'])->withoutScopedBindings()->name('webhook-deliveries.show');
            Route::post('webhook-deliveries/{webhookDelivery}/resend', [DeveloperController::class, 'resend'])->withoutScopedBindings()->middleware('throttle:30,1')->name('webhook-deliveries.resend');
            Route::middleware('two-factor')->group(function () {
                Route::post('api-keys/{apiKey}/webhook-endpoint', [DeveloperController::class, 'storeEndpoint'])->middleware('throttle:10,1')->name('api-keys.webhook-endpoint.store');
                Route::patch('webhook-endpoints/{webhookEndpoint}', [DeveloperController::class, 'updateEndpoint'])->withoutScopedBindings()->name('webhook-endpoints.update');
                Route::post('webhook-endpoints/{webhookEndpoint}/roll-secret', [DeveloperController::class, 'rollSecret'])->withoutScopedBindings()->name('webhook-endpoints.roll-secret');
                Route::delete('webhook-endpoints/{webhookEndpoint}', [DeveloperController::class, 'destroyEndpoint'])->withoutScopedBindings()->name('webhook-endpoints.destroy');
            });
            Route::get('api-logs', [DeveloperController::class, 'logs'])->name('api-logs');

            // SMS receipts and invoices (D-040).
            Route::get('notifications', [NotificationController::class, 'show'])->name('notifications.show');
            Route::put('notifications', [NotificationController::class, 'update'])->name('notifications.update');
            Route::get('sms-messages', [NotificationController::class, 'messages'])->name('sms-messages.index');
            Route::post('invoices/{invoice}/send-sms', [Collections\InvoiceController::class, 'sendSms'])->middleware('throttle:sms-send')->name('invoices.send-sms');
            Route::post('payments/{payment}/send-receipt', [Collections\PaymentController::class, 'sendReceipt'])->middleware('throttle:sms-send')->name('payments.send-receipt');

            // What NguzoPay charges this business (D-041).
            Route::get('pricing', [PricingController::class, 'business'])->name('pricing');

            Route::get('reports/{report}/export', [Collections\ReportController::class, 'export'])
                ->whereIn('report', array_keys(Collections\ReportController::REPORTS))->middleware('throttle:20,1')->name('reports.export');
        });

        // ── NGUZO back-office ────────────────────────────────────────
        Route::prefix('admin')->name('admin.')->middleware(['platform.admin', 'two-factor'])->group(function () {
            Route::get('security', [Admin\SecurityController::class, 'index'])->middleware('throttle:30,1')->name('security.index');
            Route::post('security', [Admin\SecurityController::class, 'control'])->middleware('throttle:10,1')->name('security.control');
            Route::get('dashboard', Admin\DashboardController::class)->name('dashboard');
            Route::get('analytics', Admin\AnalyticsController::class)->name('analytics');
            Route::get('overview', [Admin\AnalyticsController::class, 'overview'])->name('overview');
            Route::get('businesses', [Admin\BusinessReviewController::class, 'index'])->name('businesses.index');
            Route::get('merchants', [Admin\BusinessManagementController::class, 'index'])->name('merchants.index');

            // Provider routing rules (operator / amount / channel → provider).
            Route::controller(Admin\ProviderRoutingController::class)->prefix('provider-routing')->name('provider-routing.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::middleware('two-factor')->group(function () {
                    Route::post('/', 'store')->name('store');
                    Route::patch('{rule}', 'update')->name('update');
                    Route::delete('{rule}', 'destroy')->name('destroy');
                });
            });

            // Platform-wide transactions, with the same Print/Export as merchants.
            Route::controller(Admin\TransactionController::class)->group(function () {
                Route::get('payments', 'payments')->name('payments');
                Route::get('payment-intents', 'requests')->name('payment-intents');
                Route::get('settlements', 'settlements')->name('settlements');
                Route::get('settlements/{settlement}', 'settlement')->name('settlements.show');
                Route::get('bank-calls', 'bankCalls')->name('bank-calls');
                Route::get('payouts', 'payouts')->name('payouts');
                Route::get('reports/{report}/export', 'exportAdmin')->middleware('throttle:20,1')->name('reports.export');
            });

            Route::get('payouts/{payout}', [Admin\PayoutController::class, 'show'])->name('payouts.show');
            Route::middleware('two-factor')->group(function () {
                Route::post('payouts/{payout}/processing', [Admin\PayoutController::class, 'processing'])->name('payouts.processing');
                Route::post('payouts/{payout}/complete', [Admin\PayoutController::class, 'complete'])->name('payouts.complete');
                Route::post('payouts/{payout}/fail', [Admin\PayoutController::class, 'fail'])->name('payouts.fail');
                Route::post('payouts/{payout}/name-check', [Admin\PayoutController::class, 'nameCheck'])->middleware('throttle:20,1')->name('payouts.name-check');
                Route::post('payouts/{payout}/send-azampay', [Admin\PayoutController::class, 'sendAzampay'])->middleware('throttle:20,1')->name('payouts.send-azampay');
                Route::post('payouts/{payout}/check-azampay', [Admin\PayoutController::class, 'checkAzampay'])->middleware('throttle:20,1')->name('payouts.check-azampay');
                Route::post('payouts/{payout}/send/{rail}', [Admin\PayoutController::class, 'sendRail'])->whereIn('rail', ['azampay', 'snippe', 'selcom'])->middleware('throttle:20,1')->name('payouts.send-rail');
                Route::post('payouts/{payout}/check-rail', [Admin\PayoutController::class, 'checkAzampay'])->middleware('throttle:20,1')->name('payouts.check-rail');
            });

            // Exception desk (P2-1, D-049): suspense items, maker-checker on money actions.
            Route::controller(Admin\SuspenseController::class)->prefix('suspense')->name('suspense.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('lookup', 'lookup')->name('lookup');
                Route::get('events', 'events')->name('events');
                Route::get('{suspenseItem}', 'show')->name('show');
                Route::post('{suspenseItem}/notes', 'note')->name('note');
                Route::middleware('two-factor')->group(function () {
                    Route::post('/', 'store')->name('store');
                    Route::post('{suspenseItem}/propose', 'propose')->name('propose');
                    Route::post('{suspenseItem}/approve', 'approve')->name('approve');
                    Route::post('{suspenseItem}/reject', 'reject')->name('reject');
                    Route::post('{suspenseItem}/withdraw', 'withdraw')->name('withdraw');
                    Route::post('{suspenseItem}/refunded', 'refunded')->name('refunded');
                    Route::post('{suspenseItem}/dismiss', 'dismiss')->name('dismiss');
                });
            });

            Route::get('integrations', Admin\IntegrationController::class)->name('integrations');
            Route::get('provider-blocks', [Admin\ProviderAdminController::class, 'blocks'])->name('provider-blocks');

            // Rate cards (D-041): platform prices and per-business overrides.
            Route::get('rate-cards', [PricingController::class, 'index'])->name('rate-cards.index');
            Route::get('rate-cards/quote', [PricingController::class, 'quote'])->name('rate-cards.quote');
            Route::middleware('two-factor')->group(function () {
                Route::post('rate-cards', [PricingController::class, 'store'])->name('rate-cards.store');
                Route::patch('rate-cards/{rateCard}', [PricingController::class, 'update'])->name('rate-cards.update');
                Route::delete('rate-cards/{rateCard}', [PricingController::class, 'destroy'])->name('rate-cards.destroy');
            });

            Route::get('staff', [Admin\StaffController::class, 'index'])->name('staff.index');
            Route::middleware('two-factor')->group(function () {
                Route::post('staff', [Admin\StaffController::class, 'store'])->name('staff.store');
                Route::delete('staff/{user}', [Admin\StaffController::class, 'destroy'])->name('staff.destroy');
            });

            Route::prefix('businesses/{business}')->name('businesses.')->scopeBindings()
                ->controller(Admin\BusinessReviewController::class)->group(function () {
                    Route::get('/', 'show')->name('show');
                    Route::get('documents/{document}', 'downloadDocument')->name('documents.download');
                    Route::get('performance', [Admin\BusinessManagementController::class, 'performance'])->name('performance');
                    Route::get('providers', [Admin\ProviderAdminController::class, 'business'])->name('providers');

                    // Decisions need two-step verification (plan §7).
                    Route::middleware('two-factor')->group(function () {
                        Route::post('recommend', 'recommend')->name('recommend');
                        Route::post('decide', 'decide')->name('decide');
                        Route::post('suspend', 'suspend')->name('suspend');
                        Route::post('reinstate', 'reinstate')->name('reinstate');
                        Route::post('request-changes', 'requestChanges')->name('request-changes');
                        Route::delete('/', 'destroy')->name('destroy');
                        Route::patch('documents/{document}', 'reviewDocument')->name('documents.review');
                        Route::patch('sender-ids/{senderId}', 'senderIdStatus')->name('sender-ids.status');
                        Route::put('pricing', [Admin\BusinessManagementController::class, 'updatePricing'])->name('pricing');
                        Route::post('providers/{provider}/block', [Admin\ProviderAdminController::class, 'block'])->name('providers.block');
                        Route::post('providers/{provider}/unblock', [Admin\ProviderAdminController::class, 'unblock'])->name('providers.unblock');
                    });
                });

            // Fees on own provider accounts, billed monthly (D-043).
            Route::get('fee-statements', [Admin\ProviderAdminController::class, 'statements'])->name('fee-statements.index');
            Route::post('fee-statements/{feeStatement}/settle', [Admin\ProviderAdminController::class, 'settle'])->middleware('two-factor')->name('fee-statements.settle');

            Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
            Route::get('users/{user}', [Admin\UserController::class, 'show'])->name('users.show');
            Route::get('audit-logs', Admin\AuditLogController::class)->name('audit');

            // Support inbox: list, open, reply to and close merchant tickets.
            Route::controller(Admin\SupportController::class)->prefix('support')->name('support.')->group(function () {
                Route::get('tickets', 'index')->name('tickets.index');
                Route::get('tickets/{ticket}', 'show')->name('tickets.show');
                Route::patch('tickets/{ticket}', 'update')->name('tickets.update');
                Route::post('tickets/{ticket}/reply', 'reply')->name('tickets.reply');
                Route::post('tickets/{ticket}/close', 'close')->name('tickets.close');
            });
        });
    });
});
