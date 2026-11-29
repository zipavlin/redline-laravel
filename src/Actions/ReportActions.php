<?php

namespace Zipavlin\Redline\Actions;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;
use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Enums\Priority;
use Zipavlin\Redline\Enums\QueryCapability;
use Zipavlin\Redline\Enums\Role;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Exceptions\InvalidStatusTransition;
use Zipavlin\Redline\Http\Query\ResourceQuery;
use Zipavlin\Redline\Mail\NewReportMail;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\RedlineServiceProvider;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\HtmlSanitizer;
use Zipavlin\Redline\Support\SafeLog;
use Zipavlin\Redline\Support\SystemData;

/**
 * THE report read+write path, shared by the HTTP controllers and the MCP tools
 *
 * The class is HTTP-agnostic: it never calls abort() directly. Failures come
 * back as package domain exceptions (see the Exceptions namespace) or Laravel
 * ValidationException, which the redline API group renders to today's
 * 403/404/422 envelopes and a tool maps to an actionable error message.
 */
class ReportActions extends Action
{
    public function __construct(private readonly StorageProvider $storage) {}

    /**
     * The grammar-driven collection read (HTTP GET /report, MCP report_list):
     * paginated / sorted / filtered, shaped by `include[]`. A role whose list
     * cell is `own` (the guest) sees only its own reports; every other role
     * sees all of them unless `filter[mine]=1` is sent. The caller's user is
     * read from the request itself - MCP tools pass a synthetic request
     * carrying their authenticated caller (see Mcp\Concerns\CanBuildQueryRequests).
     */
    public function list(Request $request): array
    {
        $this->assertAllowed($this->requestUser($request), Operation::LIST);

        return Report::resourceQuery($this->scopedRequest($request))
            ->use(QueryCapability::FILTER, QueryCapability::INCLUDE, QueryCapability::SORT, QueryCapability::PAGINATE)
            ->parse()
            ->list();
    }

    /**
     * The aggregate read (HTTP GET /report/aggregate). `filter[...]` scopes
     * which rows the aggregate is computed over.
     */
    public function aggregate(Request $request): array
    {
        $this->assertAllowed($this->requestUser($request), Operation::LIST);

        return Report::resourceQuery($this->scopedRequest($request))
            ->use(QueryCapability::FILTER, QueryCapability::AGGREGATE, QueryCapability::GROUP)
            ->parse()
            ->aggregate();
    }

    /**
     * A collection read's base filter: when the caller's list cell is `own`
     * its rows are scoped through the grammar's existing mine filter, so HTTP
     * and MCP cannot diverge. The grammar's own `mine` resolver enforces the
     * same author predicate, so a caller-sent mine variant cannot widen it.
     */
    private function scopedRequest(Request $request): Request
    {
        if (Abilities::reach($this->requestUser($request), 'report', 'list') === 'own') {
            $request->query->set('filter', array_merge(
                (array) $request->query('filter', []),
                ['mine' => '1'],
            ));
        }

        return $request;
    }

    /**
     * A single report shaped by `include[]` (HTTP GET /report/{report}). Pure
     * read: `system` is developer-only and has `browser.user_agent` stripped
     * regardless of role. The HTTP endpoint's new -> noticed auto-acknowledge
     * is NOT part of this method - each surface keeps its guard and calls
     * updateStatus() itself (ReportController::show, the report_get tool), and
     * show() runs includeQuery() first so the read is validated before the
     * write.
     */
    public function get(Request $request, Report $report): array
    {
        return $this->includeQuery($request, $this->requestUser($request), $report)->hydrate($report);
    }

    /**
     * The VIEW gate plus the parsed `include[]` query of a single-report read,
     * on its own so a caller that mutates AROUND the read can validate the read
     * FIRST: ReportController::show acknowledges a new report, and a request
     * that is refused or 422s on `include[]` must never leave that write
     * behind.
     */
    public function includeQuery(Request $request, User $user, Report $report): ResourceQuery
    {
        $this->assertAllowed($user, Operation::VIEW, $report);

        return Report::resourceQuery($request)
            ->use(QueryCapability::INCLUDE)
            ->parse();
    }

    /**
     * File a new report (HTTP POST /report and MCP report_create).
     *
     * @param  array<string, mixed>  $payload
     */
    public function create(User $user, array $payload): Report
    {
        $this->assertAllowed($user, Operation::CREATE);

        $validated = Validator::make($payload, self::storeRules())->validate();

        if (array_key_exists('due_at', $validated)) {
            $validated['due_at'] = self::parseDueAt($validated['due_at']);
        }

        $validated['body'] = HtmlSanitizer::clean((string) $validated['body']);

        if (array_key_exists('system', $validated)) {
            // Ownership before sanitising: warnings about a section that is
            // discarded anyway would only be noise. `server` is written below.
            if (is_array($validated['system'])) {
                foreach (['server'] as $owned) {
                    if (array_key_exists($owned, $validated['system'])) {
                        SafeLog::warning("redline: system data dropped section '{$owned}': the backend owns and rewrites it");
                        unset($validated['system'][$owned]);
                    }
                }
            }

            $validated['system'] = SystemData::sanitise($validated['system']);
        }

        $backend = array_filter([
            'server' => $this->serverSection($validated['url']),
        ], fn (mixed $section): bool => $section !== null && $section !== []);

        if ($backend !== []) {
            $validated['system'] = array_merge(
                is_array($validated['system'] ?? null) ? $validated['system'] : [],
                $backend,
            );
        }

        $report = app(Report::class)->create(array_merge($validated, [
            'author_id' => $user->id,
            'status' => Status::NEW->value,
        ]));

        $this->notifyNewReport($report, $user);

        return $report->fresh();
    }

    /**
     * The backend's own `server` section: resolved from the report's own url,
     * never from the current request - an MCP report_create request is
     * synthetic, so its Host header is the client's, not the reported page's.
     * app.url declares the app's host; the guard compares hosts only (ports
     * ignored - localhost:8000 and localhost are the same app) before any
     * route matching, so a relative or malformed url - `url` validation is
     * only a string cap - never reaches Request::create(), and so does an
     * unset or unparseable app.url.
     *
     * The section is omitted - never filled with nulls - when the url
     * resolves to nothing, to a fallback route, to a closure action, to a
     * foreign host or to a non-GET method (the reported thing is a page), and
     * when app.url is unset or unparseable. An invokable controller stores
     * `Class@__invoke`; an unnamed route stores the controller alone - a key
     * with no value is absent, not null. `route_parameters` holds the route's
     * `name => value` parameter map, `none` when no parameter has a value, and
     * the route's default where an optional segment is absent.
     *
     * Written after sanitising so its three server-authored values stay
     * outside the client-content byte cap: re-sanitising could evict client
     * sections to make room, which the ownership rule forbids.
     *
     * Anything the derivation throws (a parse_url ValueError, a
     * Request::create BadRequestException) means omit, never fail the report:
     * the outer catch logs one warning naming only the exception class
     * (constant per request, no client input) and omits. The named catches
     * inside are the documented silent misses (no page identity), distinct
     * from a resolver that stopped working.
     */
    private function serverSection(string $url): ?array
    {
        try {
            $host = parse_url($url, PHP_URL_HOST);
            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

            if (! is_string($host) || $host === '' || ! is_string($appHost)
                || $appHost === '' || strtolower($host) !== strtolower($appHost)) {
                return null;
            }

            try {
                $route = app('router')->getRoutes()->match(Request::create($url, 'GET'));
            } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
                return null;
            }

            if ($route->isFallback) {
                return null;
            }

            $uses = $route->getAction('uses');

            if (! is_string($uses)) { // a Closure is the only non-string shape a servable route has
                return null;
            }

            $routeParameters = $route->parametersWithoutNulls();
            $routeName = $route->getName();
            $controller = str($uses)->afterLast('\\')->toString();

            if (($routeName === null || $routeName === '') && $controller === '' && $routeParameters === []) {
                return null;
            }

            return array_filter(
                [
                    'route_name' => $routeName,
                    'route_parameters' => $routeParameters === [] ? 'none' : $routeParameters,
                    'controller' => $controller,
                ],
                fn (mixed $value): bool => $value !== null && $value !== '',
            );
        } catch (Throwable $e) {
            SafeLog::warning('redline: system data omitted the server section: '.$e::class);

            return null;
        }
    }

    /**
     * Rewrite a report's body (HTTP PATCH /report/{report}). Author only -
     * developers/admins must not rewrite someone else's body.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateBody(Report $report, User $user, array $payload): Report
    {
        $this->assertAllowed($user, Operation::EDIT, $report);

        $validated = Validator::make($payload, ['body' => ['required', 'string']])->validate();
        $validated['body'] = HtmlSanitizer::clean((string) $validated['body']);

        $report->update($validated);

        return $report->fresh();
    }

    /**
     * Move a report along the status lifecycle (HTTP PATCH
     * /report/{report}/status and MCP report_update_status).
     *
     * Two layers, in a fixed order shared by both surfaces: the `set_status`
     * cell (who may attempt a change), status validation (422), then the named
     * target set intersected with the lifecycle chain (403), then - with the
     * previous status captured BEFORE the update - the Commit side effect.
     *
     * A null caller is refused by the cell check rather than by a type error,
     * so a surface that resolves its caller through the sealed resolver can
     * call this directly.
     *
     * @param  mixed  $statusValue  the raw wire value: untrusted, so its
     *                              validation stays here (a 422, not a type error)
     */
    public function updateStatus(Report $report, ?User $user, mixed $statusValue): Report
    {
        if ($user === null || ! Abilities::allows($user, 'report', 'set_status', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $validated = Validator::make(['status' => $statusValue], [
            'status' => ['required', Rule::enum(Status::class)],
        ])->validate();

        $target = Status::from($validated['status']);
        $previous = Status::from($report->status);
        $allowed = $report->allowedStatusTargets($user);

        if (! in_array($target, $allowed, true)) {
            throw new InvalidStatusTransition($previous, $target, $allowed);
        }

        $report->update(['status' => $target->value]);

        $this->assignAcceptor($report, $previous, $target, $user);

        return $report->fresh();
    }

    /**
     * Set the priority (HTTP PATCH /report/{report}/priority). The
     * `assign_priority` cell lets owners and developers through. Unlike status
     * there is no transition graph - any of the four levels is settable at any
     * time.
     */
    public function updatePriority(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'assign_priority', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $validated = $request->validate([
            'priority' => ['required', Rule::enum(Priority::class)],
        ]);

        $report->update(['priority' => $validated['priority']]);

        return $report->fresh();
    }

    /**
     * Set or clear the triage deadline (HTTP PATCH /report/{report}/due_at).
     * The field is `present` (an absent key is a 422) but `nullable`: a
     * timestamp sets the deadline, an explicit `null` clears it. Any accepted
     * RFC3339 offset is normalized to UTC before it touches storage, so the
     * client's local wall clock is only ever a wire format.
     */
    public function updateDueAt(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'assign_due_at', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $validated = $request->validate([
            'due_at' => ['present', 'nullable', 'date'],
        ]);

        $report->update(['due_at' => self::parseDueAt($validated['due_at'])]);

        return $report->fresh();
    }

    /**
     * Relocate the pin (HTTP POST /report/{report}/move). Own or developer+.
     */
    public function updatePin(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'move_pin', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $validated = $request->validate([
            'x' => ['required', 'numeric'],
            'y' => ['required', 'numeric'],
            'scroll_x' => ['nullable', 'numeric'],
            'scroll_y' => ['nullable', 'numeric'],
            'prefer_selector' => ['nullable', 'boolean'],
        ]);

        $report->update(['pin' => $validated]);

        return $report->fresh();
    }

    /**
     * Delete a report and its associated media files (member rows cascade in
     * the database). Own or admin.
     */
    public function delete(Report $report, User $user): void
    {
        $this->assertAllowed($user, Operation::DELETE, $report);

        $report->load(['screenshot', 'video']);

        $this->storage->deleteScreenshot($report->screenshot?->path);
        $this->storage->deleteVideo($report->video?->path);

        $report->delete();
    }

    /**
     * The POST /report validation rule set. On HTTP these run through the
     * error bag exactly as `$request->validate()` did; MCP turns the same
     * ValidationException into an actionable 422-equivalent (contract section
     * 4).
     *
     * @return array<string, mixed>
     */
    public static function storeRules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2048'],
            'location' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'pin' => ['nullable', 'array'],
            'pin.x' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pin.y' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'pin.prefer_selector' => ['nullable', 'boolean'],
            'pin.scroll_x' => ['nullable', 'numeric'],
            'pin.scroll_y' => ['nullable', 'numeric'],
            'element' => ['nullable', 'string'],
            'system' => [
                'nullable',
                'array',
                // A non-empty JSON array is a wrong type for `system` (422),
                // but decodes to a PHP list the `array` rule accepts. `[]` is
                // exempt: `{}` and `[]` both decode to PHP [] and cannot be
                // told apart, and `{}` must stay "no system data". Custom
                // rules still run after a sibling rule failed, so a non-array
                // (already 422'd) must not reach the check.
                static function (string $attribute, mixed $value, Closure $fail) {
                    if (is_array($value) && array_is_list($value) && $value !== []) {
                        $fail("The {$attribute} field must be an object of sections, not a list.");
                    }
                },
            ],
            'priority' => ['sometimes', Rule::enum(Priority::class)],
            'due_at' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * Parse an accepted RFC3339-style timestamp into the UTC instant stored in
     * the deadline column. A null passes straight through so "clear" stays a
     * no-op.
     */
    public static function parseDueAt(mixed $dueAt): ?Carbon
    {
        return $dueAt === null ? null : Carbon::parse((string) $dueAt)->utc();
    }

    /**
     * The developer Claim action (`noticed -> progress`) records the acting
     * user as a collaborator so the board shows who picked the report up. The
     * author is never a member and an ineligible (pending/guest) actor is
     * skipped; the assignment is best-effort and must never fail the status
     * change it accompanies.
     */
    private function assignAcceptor(Report $report, Status $previous, Status $target, User $user): void
    {
        if ($previous !== Status::NOTICED || $target !== Status::PROGRESS) {
            return;
        }

        if (! $user->isEligibleMember || $report->isAuthoredBy($user->id)) {
            return;
        }

        try {
            $report->members()->syncWithoutDetaching([$user->id]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Email developers/admins (except the reporter) that a new report was
     * filed. Users who opted out via their notify_new_reports preference are
     * skipped. No-op unless a mailer is configured; failures are swallowed (see
     * RedlineServiceProvider::mail()).
     */
    private function notifyNewReport(Report $report, User $reporter): void
    {
        $recipients = app(User::class)
            ->whereIn('role', [Role::DEVELOPER->value, Role::ADMIN->value])
            ->where('notify_new_reports', true)
            ->where('id', '!=', $reporter->id)
            ->pluck('email')
            ->filter()
            ->values()
            ->all();

        if (empty($recipients)) {
            return;
        }

        $text = trim(strip_tags((string) $report->body));
        $title = Str::limit($text, 80) ?: 'Untitled report';
        $description = Str::limit($text, 2000) ?: 'Untitled report';
        $url = rtrim($this->storage->dashboardUrl(), '/').'?redline-report='.$report->id;

        RedlineServiceProvider::mail($recipients, new NewReportMail($reporter->name, $title, $description, $url));
    }
}
