<?php

namespace Zipavlin\Redline\Mcp\Concerns;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Zipavlin\Redline\Models\User;

/**
 * Synthetic HTTP requests for the MCP read tools.
 *
 * MUST carry the caller's user resolver every time: without it `filter[mine]`
 * silently returns zero rows and developer gates degrade to reporter payloads.
 */
trait CanBuildQueryRequests
{
    /** Hard cap on `per_page` for every MCP collection tool (MCP contract). */
    protected const MCP_MAX_PER_PAGE = 50;

    /** `per_page` when the caller sends none; the collection envelope always carries it. */
    protected const MCP_DEFAULT_PER_PAGE = 50;

    /**
     * @param  array<string, mixed>  $query  filter[], include[], sort[], paginate[]
     */
    protected function queryRequest(array $query, ?User $user): Request
    {
        $request = Request::create('/redline/api/report', 'GET', $query);
        $request->setUserResolver(fn (): ?User => $user);

        return $request;
    }

    /**
     * A numeric per_page is clamped to the cap; non-numeric passes through untouched
     * so the grammar reports its own error instead of a silently substituted default.
     * Only for tools whose pagination runs through the grammar.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function paginateQuery(array $arguments): array
    {
        $perPage = $arguments['per_page'] ?? null;

        $paginate = [
            'per_page' => is_numeric($perPage)
                ? min((int) $perPage, self::MCP_MAX_PER_PAGE)
                : ($perPage ?? self::MCP_DEFAULT_PER_PAGE),
        ];

        if (array_key_exists('page', $arguments)) {
            $paginate['page'] = $arguments['page'];
        }

        return $paginate;
    }

    /**
     * Rules mirror the grammar; an omitted per_page is the cap default, never unbounded.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: int, 1: int} [perPage, page]
     */
    protected function paginationBounds(array $arguments): array
    {
        $perPage = $arguments['per_page'] ?? null;
        $page = $arguments['page'] ?? null;

        if ($perPage !== null && ! is_numeric($perPage)) {
            throw ValidationException::withMessages([
                'per_page' => ['per_page must be an integer between 1 and '.self::MCP_MAX_PER_PAGE.'.'],
            ]);
        }

        if ($page !== null && ! is_numeric($page)) {
            throw ValidationException::withMessages([
                'page' => ['page must be an integer of 1 or greater.'],
            ]);
        }

        $boundedPerPage = $perPage === null
            ? self::MCP_DEFAULT_PER_PAGE
            : min((int) $perPage, self::MCP_MAX_PER_PAGE);

        if ($boundedPerPage < 1) {
            throw ValidationException::withMessages([
                'per_page' => ['per_page must be an integer between 1 and '.self::MCP_MAX_PER_PAGE.'.'],
            ]);
        }

        $boundedPage = $page === null ? 1 : (int) $page;

        if ($boundedPage < 1) {
            throw ValidationException::withMessages([
                'page' => ['page must be an integer of 1 or greater.'],
            ]);
        }

        return [$boundedPerPage, $boundedPage];
    }
}
