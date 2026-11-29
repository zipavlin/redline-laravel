<?php

namespace Zipavlin\Redline\Mcp\Concerns;

use Illuminate\Http\Request as HttpRequest;
use Laravel\Mcp\Response;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\CallerResolver;

/**
 * Who is calling a tool, plus the shared no-caller rejection.
 */
trait HasCaller
{
    /**
     * Null only when the wire path is bypassed - unreachable behind RedlineApiAuth.
     */
    protected function caller(HttpRequest $incoming): ?User
    {
        return CallerResolver::find($incoming);
    }

    protected function unauthenticatedResponse(): Response
    {
        return Response::error('No authenticated Redline user on this request.');
    }
}
