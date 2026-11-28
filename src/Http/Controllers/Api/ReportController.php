<?php

namespace Zipavlin\Redline\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Zipavlin\Redline\Actions\ReportActions;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Http\Query\QuerySchema;
use Zipavlin\Redline\Http\Query\ResourceQuery;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Members;
use Zipavlin\Redline\Support\SystemData;

/**
 * @see QuerySchema   the query grammar wire format (filter[]/include[]/sort[]/
 *                    paginate[]/aggregate[]) - the full reference lives there,
 *                    since the grammar is resource-agnostic, not report-specific.
 * @see ResourceQuery parsing + validation + apply (entry point: Report::resourceQuery())
 */
class ReportController extends Controller
{
    public function __construct(private readonly ReportActions $actions) {}

    /**
     * GET /redline/api/report
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->actions->list($request));
    }

    /**
     * GET /redline/api/report/aggregate
     */
    public function aggregate(Request $request): JsonResponse
    {
        return response()->json($this->actions->aggregate($request));
    }

    /**
     * GET /redline/api/report/{report}
     */
    public function show(Request $request, Report $report): JsonResponse
    {
        // HTTP's new -> noticed auto-acknowledge, through the same write path
        // the MCP report_get mark_noticed input uses - no duplicated semantics.
        // The seam owns the decision: every non-developer caller gets a plain
        // read.
        $user = $this->authUser($request);

        // Validate the READ first - the VIEW gate and the include[] grammar run
        // before the acknowledge below, so a request that is refused or 422s can
        // never leave the status write behind.
        $query = $this->actions->includeQuery($request, $user);

        if (Abilities::shouldAutoAcknowledge($user, $report)) {
            $report = $this->actions->updateStatus($report, $user, Status::NOTICED->value);
        }

        // Hydrated from the fresh post-write state, through the query that was
        // already validated above.
        return response()->json($query->hydrate($report));
    }

    /**
     * POST /redline/api/report
     *
     * Submit a new report. Guest mode → attribute to shared Guest user.
     */
    public function store(Request $request): JsonResponse
    {
        $report = $this->actions->create($this->authUser($request), $request->all());

        return response()->json($this->serializedReport($report, $this->authUser($request)), 201);
    }

    /**
     * PATCH /redline/api/report/{report}
     *
     * Update body text only.
     */
    public function updateBody(Request $request, Report $report): JsonResponse
    {
        $report = $this->actions->updateBody($report, $this->authUser($request), $request->all());

        return response()->json($this->serializedReport($report, $this->authUser($request)));
    }

    /**
     * POST /redline/api/report/{report}/move
     */
    public function updatePin(Request $request, Report $report): JsonResponse
    {
        $report = $this->actions->updatePin($report, $this->authUser($request), $request);

        return response()->json($this->serializedReport($report, $this->authUser($request)));
    }

    /**
     * PATCH /redline/api/report/{report}/status
     */
    public function updateStatus(Request $request, Report $report): JsonResponse
    {
        $fresh = $this->actions->updateStatus($report, $this->authUser($request), $request->input('status'));

        return response()->json($this->serializedReport($fresh, $this->authUser($request)) + [
            'members' => Members::forReport($fresh),
        ]);
    }

    /**
     * PATCH /redline/api/report/{report}/priority
     */
    public function updatePriority(Request $request, Report $report): JsonResponse
    {
        $report = $this->actions->updatePriority($report, $this->authUser($request), $request);

        return response()->json($this->serializedReport($report, $this->authUser($request)));
    }

    /**
     * PATCH /redline/api/report/{report}/due_at
     */
    public function updateDueAt(Request $request, Report $report): JsonResponse
    {
        $report = $this->actions->updateDueAt($report, $this->authUser($request), $request);

        return response()->json($this->serializedReport($report, $this->authUser($request)));
    }

    /**
     * DELETE /redline/api/report/{report}
     */
    public function destroy(Request $request, Report $report): Response
    {
        $this->actions->delete($report, $this->authUser($request));

        return response()->noContent();
    }

    /**
     * One write response: the model's serialization (toArray() never emits
     * system), plus `system` through the single projection - a developer
     * caller always carries the key, null when there is no data; any other
     * caller gets no system key at all.
     */
    private function serializedReport(Report $report, ?User $user): array
    {
        $body = $report->toArray();

        if (Abilities::canViewSystem($user)) {
            $body['system'] = SystemData::forViewer($user, $report->system);
        }

        return $body;
    }
}
