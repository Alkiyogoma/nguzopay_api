<?php

use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureAzampayBillPay;
use App\Http\Middleware\EnsureBillerSource;
use App\Http\Middleware\EnsureNmbToken;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureTwoFactorEnabled;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\LogBillerCall;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TrustPortalClientIp;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'platform.admin' => EnsurePlatformAdmin::class,
            'two-factor' => EnsureTwoFactorEnabled::class,
            'biller.source' => EnsureBillerSource::class,
            'nmb.token' => EnsureNmbToken::class,
            'azampay.billpay' => EnsureAzampayBillPay::class,
            'biller.log' => LogBillerCall::class,
            'api.key' => AuthenticateApiKey::class,
            'api.log' => LogApiRequest::class,
        ]);
        $middleware->append(SecurityHeaders::class);
        // The portal on Vercel sends the browser's IP with a shared secret (D-046). Runs first.
        $middleware->prepend(TrustPortalClientIp::class);
        // The Next.js portal proxies API calls and forwards the client IP, so
        // rate limits and audit logs see the real user, not the proxy.
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', '127.0.0.1,::1'))));
        // API clients get a 401, never a redirect to a login page.
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'code']);

        // Merchant API: every error is {"message", "code"} (+ "errors" for validation), and never
        // names internal classes (documented in the portal's API docs).
        $merchant = fn (Request $request) => $request->is('api/v1/merchant/*');
        $exceptions->render(function (ValidationException $e, Request $request) use ($merchant) {
            return $merchant($request) ? response()->json(['message' => $e->getMessage(), 'code' => 'validation_failed', 'errors' => $e->errors()], $e->status) : null;
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($merchant) {
            return $merchant($request) ? response()->json(['message' => 'Not found.', 'code' => 'not_found'], 404) : null;
        });
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) use ($merchant) {
            return $merchant($request) ? response()->json(['message' => 'Too many requests. Slow down and retry after the Retry-After seconds.', 'code' => 'rate_limited'], 429, $e->getHeaders()) : null;
        });
    })->create();
