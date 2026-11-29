<?php

namespace Zipavlin\Redline\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Zipavlin\Redline\Actions\MemberActions;
use Zipavlin\Redline\Models\Report;

/**
 * The write side of the report-user pivot; reads (include[members], filter[member])
 * live on Report::querySchema(). Both endpoints answer with the report's full,
 * name-sorted member list so the client never has to refetch or reconcile.
 */
class MemberController extends Controller
{
    public function __construct(private readonly MemberActions $actions) {}

    /**
     * POST /redline/api/report/{report}/member
     */
    public function store(Request $request, Report $report): JsonResponse
    {
        return response()->json(['members' => $this->actions->store($this->authUser($request), $request, $report)]);
    }

    /**
     * DELETE /redline/api/report/{report}/member
     */
    public function destroy(Request $request, Report $report): JsonResponse
    {
        return response()->json(['members' => $this->actions->destroy($this->authUser($request), $request, $report)]);
    }
}
