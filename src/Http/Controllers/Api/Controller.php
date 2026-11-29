<?php

namespace Zipavlin\Redline\Http\Controllers\Api;

use Illuminate\Http\Request;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\CallerResolver;

/**
 * Shared plumbing for the API controllers; operation gates live in the Actions layer.
 */
class Controller extends \Illuminate\Routing\Controller
{
    protected function authUser(Request $request): User
    {
        return CallerResolver::assert($request);
    }
}
