<?php

namespace Zipavlin\Redline\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Zipavlin\Redline\Support\Origin;

/**
 * Package-owned double-submit CSRF for cookie-authenticated requests.
 *
 * Runs after RedlineApiAuth. A cookie-authenticated state-changing request must
 * echo the non-HttpOnly `redline_csrf` cookie in the X-Redline-CSRF header
 * (constant-time comparison, otherwise 419), and an Origin header, when
 * present, must match the request's scheme+host or redline.auth.allowed_origins
 * (403, defense-in-depth). Bearer-authenticated and safe methods pass through.
 */
class RedlineCsrf
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get('redline_auth_source') !== 'cookie') {
            return $next($request);
        }

        if (! in_array($request->getMethod(), ['POST', 'PATCH', 'DELETE', 'PUT'], true)) {
            return $next($request);
        }

        // Defense-in-depth: a browser never sends a cross-origin request whose
        // Origin matches us, so a foreign Origin is grounds for rejection even
        // with a valid CSRF token in hand.
        if ($request->headers->has('Origin') && ! Origin::allows($request)) {
            return response()->json(['message' => 'Forbidden origin.'], 403);
        }

        $cookie = $request->cookie(config('redline.auth.csrf_cookie', 'redline_csrf'));
        $header = $request->header(config('redline.auth.csrf_header', 'X-Redline-CSRF'));

        if ($cookie === null || $header === null || ! hash_equals($cookie, $header)) {
            return response()->json(['message' => 'CSRF token mismatch.'], 419);
        }

        return $next($request);
    }
}
