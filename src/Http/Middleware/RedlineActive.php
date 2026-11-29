<?php

namespace Zipavlin\Redline\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Zipavlin\Redline\Providers\Guard\GuardProvider;

/**
 * Per-request guard gate for the whole Redline HTTP surface (api + web + mcp).
 *
 * Uses shouldServeRoutes(), not isActive(): it runs BEFORE the session stack
 * (EncryptCookies/StartSession nest inside the group), where a session guard
 * cannot answer yet. Guards on the default reduce it to isActive(), so
 * per-request enforcement survives a route cache compiled in another
 * environment; REDLINE_GUARD_EXCLUDE only skips widget injection, never the
 * surface. LaravelGuardProvider overrides both predicates to always true for
 * the same reason and enforces per request in isActive() instead - calling
 * isActive() here would 404 every API request, the POST /auth/login session
 * exchange included.
 *
 * The middleware parameter picks the denial: 404 for the API groups, whose
 * routes are simply absent on an inactive host (keeps the observable behaviour
 * and avoids an existence oracle), and :403 for the web group to match the
 * dashboard shell's documented denial.
 *
 * On the MCP route this is FIRST in the group, so all three shapes laravel/mcp
 * registers 404 before any authentication or rate-limiter side effect.
 */
class RedlineActive
{
    public function handle(Request $request, Closure $next, int $status = 404): Response
    {
        if (! app(GuardProvider::class)->shouldServeRoutes($request)) {
            abort($status);
        }

        return $next($request);
    }
}
