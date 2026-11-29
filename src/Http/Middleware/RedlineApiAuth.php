<?php

namespace Zipavlin\Redline\Http\Middleware;

use Closure;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Exceptions\Unauthenticated;
use Zipavlin\Redline\Models\Token;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Abilities;

/**
 * Verifies Redline credentials on every protected API route.
 *
 * Two token shapes dispatch on the Authorization: Bearer header only: `rlm_`
 * MCP API tokens, and anything else as a JWT. The redline_token cookie is a
 * same-origin JWT fallback; an `rlm_` cookie value is rejected. The query
 * string is never accepted either way (it leaks into logs/Referer).
 *
 * The `mcp` feature check does NOT live here - it sits in the MCP route group
 * (RedlineMcpEnabled) so it covers every shape laravel/mcp registers.
 *
 * On success `redline_auth_source` is 'bearer' or 'cookie' so RedlineCsrf can
 * enforce double-submit CSRF on cookie-authenticated state-changing requests.
 */
class RedlineApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        [$token, $source] = $this->extractToken($request);

        if ($token !== null) {
            return $this->authenticate($request, $token, $source, $next);
        }

        // Contract v3: GET /auth/me completes anonymously when NO credentials
        // are presented at all (the controller answers { user: null }) - the
        // signed-out widget fires it on every mount, and a 401 to that
        // credentialed fetch pops Chrome's native Basic-Auth dialog. Presented
        // but invalid credentials are denied by the dispatch paths above and
        // never reach the controller.
        if ($request->isMethod('GET') && $request->is($this->basePath().'/api/auth/me')) {
            return $next($request);
        }

        return $this->deny($request, 'Unauthenticated.');
    }

    /**
     * The configured path prefix, trimmed of slashes. Request::is() compares
     * against the request path, which Laravel always trims, while REDLINE_PATH
     * itself may carry a leading or trailing slash (or an env var was quoted)
     * - an untrimmed needle misses every comparison and, on the MCP branch,
     * would silently downgrade the route to contract-v3 403s (losing the
     * vendor's WWW-Authenticate challenge).
     */
    private function basePath(): string
    {
        return trim(config('redline.path', 'redline'), '/');
    }

    /**
     * An authentication denial, per surface. The MCP route keeps contract-v2
     * semantics (401, plain body): MCP clients expect the 401 and laravel/mcp
     * decorates exactly 401s with its WWW-Authenticate header, and browsers
     * never surface there - they cannot hold an `rlm_` token. Everywhere
     * else (contract v3) the denial is a 403 with the stable `error` marker,
     * built by Exceptions\Unauthenticated - one home for that envelope.
     */
    private function deny(Request $request, string $message): Response
    {
        if ($request->is($this->basePath().'/api/mcp')) {
            return response()->json(['message' => $message], 401);
        }

        return (new Unauthenticated($message))->toResponse($request);
    }

    /**
     * Dispatch on the shape: only a Bearer `rlm_` value is an MCP API token.
     */
    private function authenticate(Request $request, string $token, string $source, Closure $next): Response
    {
        if ($source === 'cookie' && str_starts_with($token, 'rlm_')) {
            // API tokens are bearer-header only (see the MCP contract): one
            // arriving through the cookie path is an explicit cross-surface
            // probe, so it is rejected - never silently treated as a JWT.
            return $this->deny($request, 'Unauthenticated.');
        }

        if ($source === 'bearer' && str_starts_with($token, 'rlm_')) {
            return $this->authenticateApiToken($request, $token, $next);
        }

        return $this->authenticateJwt($request, $token, $source, $next);
    }

    private function authenticateJwt(Request $request, string $token, string $source, Closure $next): Response
    {
        $payload = $this->verifyToken($token);

        if ($payload === null) {
            return $this->deny($request, 'Invalid or expired token.');
        }

        $user = app(User::class)->find($payload->sub);

        // Reject tokens issued before a logout / password change (the
        // token_version bump invalidates every outstanding JWT for the user).
        if ($user === null || (int) ($payload->ver ?? 0) !== (int) ($user->token_version ?? 0)) {
            return $this->deny($request, 'Unauthenticated.');
        }

        // A pending (not yet approved) account may not act at all. Rejecting
        // here closes every protected endpoint in one place - including the
        // admin-only approve/reset-password routes the account must not reach.
        if (! Abilities::isApproved($user)) {
            return $this->deny($request, 'Unauthenticated.');
        }

        // Expose the verified payload so controllers (e.g. refresh) never have
        // to trust an unverified base64 decode of the token.
        $request->attributes->set('redline_token_payload', $payload);

        // Record how this request was authenticated (bearer header or cookie)
        // so downstream middleware (RedlineCsrf) can enforce cookie-only CSRF
        // on state-changing calls.
        $request->attributes->set('redline_auth_source', $source);
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }

    /**
     * Hash-lookup, then refuse revoked tokens, a stale password epoch, pending
     * users and guests.
     */
    private function authenticateApiToken(Request $request, string $plaintext, Closure $next): Response
    {
        $token = app(Token::class)
            ->where('token_hash', Token::hash($plaintext))
            ->first();

        if ($token === null || $token->isRevoked()) {
            return $this->deny($request, 'Invalid or expired token.');
        }

        $user = $token->user;

        // The user row is guaranteed by the cascade FK, but a null means the
        // credential resolves to nothing - it must not pass as anonymous.
        if (
            $user === null
            || (int) ($user->password_epoch ?? 0) !== (int) $token->security_epoch
            || ! Abilities::isApproved($user)
            || Abilities::isGuest($user)
        ) {
            return $this->deny($request, 'Unauthenticated.');
        }

        $token->forceFill([
            'last_used_at' => now(),
            'last_used_ip' => $request->ip(),
        ])->save();

        $request->attributes->set('redline_auth_source', 'bearer');
        $request->setUserResolver(fn () => $user);

        return $next($request);
    }

    /**
     * Bearer precedence keeps older cached widget bundles that still send the
     * header working; the cookie is the same-origin fallback.
     *
     * @return array{0: ?string, 1: string}
     */
    private function extractToken(Request $request): array
    {
        $header = $request->header('Authorization', '');

        if (str_starts_with($header, 'Bearer ')) {
            return [substr($header, 7), 'bearer'];
        }

        // Same-origin dashboard relies on the JWT cookie; the cross-origin widget
        // always sends the Authorization header. The query string is intentionally
        // NOT accepted (it leaks into logs/Referer).
        return [$request->cookie(config('redline.auth.cookie.name', 'redline_token')), 'cookie'];
    }

    private function verifyToken(string $token): ?\stdClass
    {
        try {
            return JWT::decode($token, new Key($this->signingKey(), 'HS256'));
        } catch (ExpiredException|SignatureInvalidException|\DomainException|\UnexpectedValueException $e) {
            // The denial consumed a decode failure that v2 answered with a
            // 500 - keep an operational trace of it before the refusal.
            Log::warning('redline: refusing an unverifiable token: '.$e->getMessage());

            // Malformed/structurally invalid tokens (e.g. a garbage Bearer) are
            // presented-but-invalid credentials, not incidents: refuse and
            // let the dispatch answer with the auth-denied envelope. The net
            // also swallows a too-short APP_KEY (DomainException from
            // firebase/php-jwt's Hmac key-length validation); that is a
            // deliberate trade - a miskeyed host answers with the denial
            // (an all-deny outage) instead of a loud 500 per request, so a
            // browser fetch never sees a stack failure on this path.
            return null;
        }
    }

    private function signingKey(): string
    {
        $key = config('app.key', '');

        if (str_starts_with($key, 'base64:')) {
            return base64_decode(substr($key, 7));
        }

        return $key;
    }
}
