<?php

use Illuminate\Http\Request;
use Zipavlin\Redline\Exceptions\Unauthenticated;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\CallerResolver;

function callerResolverRequest(mixed $user): Request
{
    $request = Request::create('/');
    $request->setUserResolver(static fn (?string $guard = null) => $user);

    return $request;
}

it('finds the resolved caller as the same object', function () {
    $user = new User(['name' => 'Caller', 'email' => 'caller@example.com']);

    expect(CallerResolver::find(callerResolverRequest($user)))->toBe($user);
});

it('finds no caller for an absent or foreign identity', function () {
    expect(CallerResolver::find(callerResolverRequest(null)))->toBeNull()
        ->and(CallerResolver::find(callerResolverRequest(new stdClass)))->toBeNull();
});

it('asserts the resolved caller as the same object', function () {
    $user = new User(['name' => 'Caller', 'email' => 'caller@example.com']);

    expect(CallerResolver::assert(callerResolverRequest($user)))->toBe($user);
});

it('asserts no caller for an absent or foreign identity', function () {
    expect(fn () => CallerResolver::assert(callerResolverRequest(null)))
        ->toThrow(Unauthenticated::class, 'Unauthenticated.')
        ->and(fn () => CallerResolver::assert(callerResolverRequest(new stdClass)))
        ->toThrow(Unauthenticated::class, 'Unauthenticated.');
});
