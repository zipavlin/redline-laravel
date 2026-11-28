<?php

namespace Zipavlin\Redline\Support;

use Illuminate\Http\Request;
use Zipavlin\Redline\Exceptions\Unauthenticated;
use Zipavlin\Redline\Models\User;

/**
 * The one place a request's acting user is read: assert() for HTTP surfaces
 * that must deny, find() for Actions, MCP and the grammar where a missing
 * identity is an ordinary nullable value.
 */
final class CallerResolver
{
    /**
     * The caller for an HTTP-authenticated surface, or the contract's 403.
     */
    public static function assert(Request $request): User
    {
        return self::find($request) ?? throw new Unauthenticated;
    }

    /**
     * The caller for Actions, MCP tools and the grammar, or null.
     */
    public static function find(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
