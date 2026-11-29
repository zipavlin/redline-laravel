<?php

namespace Zipavlin\Redline\Support;

use Illuminate\Http\Request;
use Zipavlin\Redline\Exceptions\Unauthenticated;
use Zipavlin\Redline\Models\User;

/**
 * The one place a request's acting user is read: assert() for HTTP surfaces
 * that must deny, find() where a missing identity is an ordinary value.
 */
final class CallerResolver
{
    public static function assert(Request $request): User
    {
        return self::find($request) ?? throw new Unauthenticated;
    }

    public static function find(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
