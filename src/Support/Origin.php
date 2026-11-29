<?php

namespace Zipavlin\Redline\Support;

use Illuminate\Http\Request;

/**
 * Shared Origin allowlist behind double-submit CSRF and the session login gate:
 * a request passes when its Origin matches the request's own scheme+host, or
 * when it is listed in the comma-separated `redline.auth.allowed_origins`
 * escape hatch for reverse-proxy setups.
 *
 * Callers own the "no Origin header" case: this only judges a present Origin.
 */
final class Origin
{
    public static function allows(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        if ($origin === $request->getSchemeAndHttpHost()) {
            return true;
        }

        $configured = config('redline.auth.allowed_origins', null);

        if (! is_string($configured) || trim($configured) === '') {
            return false;
        }

        return in_array($origin, array_map('trim', explode(',', $configured)), true);
    }
}
