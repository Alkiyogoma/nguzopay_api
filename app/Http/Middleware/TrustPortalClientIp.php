<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The portal on Vercel calls the API from addresses that change, so they can't be listed in
 * TRUSTED_PROXIES. Instead it sends the browser's IP in X-NguzoPay-Client-IP together with a
 * shared secret (PORTAL_PROXY_SECRET). When the secret matches, that IP becomes the request's
 * address for rate limits, audit logs and API logs; otherwise the header is ignored (D-046).
 *
 * Runs first, before TrustProxies. The secret header is always removed so it never reaches
 * logs or controllers.
 */
class TrustPortalClientIp
{
    public const SECRET_HEADER = 'X-NguzoPay-Proxy-Secret';

    public const IP_HEADER = 'X-NguzoPay-Client-IP';

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('nguzopay.portal.proxy_secret');
        $given = (string) $request->headers->get(self::SECRET_HEADER, '');
        $ip = trim((string) $request->headers->get(self::IP_HEADER, ''));

        $this->forget($request, self::SECRET_HEADER);
        $this->forget($request, self::IP_HEADER);

        if ($secret !== '' && $given !== '' && hash_equals($secret, $given) && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            $request->server->set('REMOTE_ADDR', $ip);
            // The address is now the browser's own; no proxy chain applies.
            $this->forget($request, 'X-Forwarded-For');
            $this->forget($request, 'Forwarded');
        }

        return $next($request);
    }

    private function forget(Request $request, string $header): void
    {
        $request->headers->remove($header);
        $request->server->remove('HTTP_'.strtoupper(str_replace('-', '_', $header)));
    }
}
