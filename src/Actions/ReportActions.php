<?php

namespace Zipavlin\Redline\Actions;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Events\ReportArchived;
use Zipavlin\Redline\Events\ReportBodyUpdated;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Events\ReportDueAtChanged;
use Zipavlin\Redline\Events\ReportPriorityChanged;
use Zipavlin\Redline\Events\ReportRestored;
use Zipavlin\Redline\Events\ReportStatusChanged;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Exceptions\InvalidStatusTransition;
use Zipavlin\Redline\Http\Query\ResourceQuery;
use Zipavlin\Redline\Mail\NewReportMail;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Providers\Storage\StorageProvider;
use Zipavlin\Redline\RedlineServiceProvider;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Events;
use Zipavlin\Redline\Support\HtmlSanitizer;
use Zipavlin\Redline\Support\SafeLog;
use Zipavlin\Redline\Support\SystemData;

/**
 * The report read+write path, shared by the HTTP controllers and the MCP tools;
 * failures are package exceptions the framework renders as 403/404/422 and a
 * tool maps to an actionable error.
 */
class ReportActions extends Action
{
    public function __construct(private readonly StorageProvider $storage) {}

    /**
     * The grammar-driven collection read; a role whose list cell is `own` sees
     * only its own reports.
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
     * The aggregate read; `filter[...]` scopes which rows it is computed over.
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
     * When the caller's list cell is `own`, scopes rows through the grammar's
     * existing mine filter so HTTP and MCP cannot diverge; the grammar's own
     * resolver enforces the same predicate, so a caller-sent variant cannot
     * widen it.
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
     * A single report shaped by `include[]`; `system` is developer-only and
     * always has `browser.user_agent` stripped. The new -> noticed
     * auto-acknowledge is each surface's own job, not this read's.
     */
    public function get(Request $request, Report $report): array
    {
        return $this->includeQuery($request, $this->requestUser($request), $report)->hydrate($report);
    }

    /**
     * The VIEW gate plus the parsed `include[]` of a single-report read, split
     * out so a caller that mutates around the read validates the read first.
     */
    public function includeQuery(Request $request, User $user, Report $report): ResourceQuery
    {
        $this->assertAllowed($user, Operation::VIEW, $report);

        return Report::resourceQuery($request)
            ->use(QueryCapability::INCLUDE)
            ->parse();
    }

    /**
     * Files a new report; shared by the HTTP endpoint and MCP report_create.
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

        $fresh = $report->fresh();

        if ($fresh !== null) {
            Events::emit(new ReportCreated($user, $fresh));

            foreach ($this->mentionedUsers($user, $fresh, (string) $fresh->body) as $mentioned) {
                Events::emit(new MemberMentioned($user, $mentioned, $fresh, $fresh));
            }

            $report = $fresh;
        }

        return $report;
    }

    /**
     * The backend's own `server` section, resolved from the report's url rather
     * than the request: an MCP report_create request carries the client's Host,
     * not the reported page's. It is omitted - never filled with nulls - unless
     * the url resolves to a GET route on the app host; empty keys are dropped.
     * Written after sanitising so its three values stay outside the client
     * content byte cap, and any derivation failure omits rather than failing
     * the report.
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
     * Rewrites a report's body; author only.
     *
     * @param  array<string, mixed>  $payload
     */
    public function updateBody(Report $report, User $user, array $payload): Report
    {
        $this->assertAllowed($user, Operation::EDIT, $report);
        $this->assertWritable($report);

        $validated = Validator::make($payload, ['body' => ['required', 'string']])->validate();
        $validated['body'] = HtmlSanitizer::clean((string) $validated['body']);

        $report->update($validated);

        $changed = $report->wasChanged();
        $fresh = $report->fresh();

        if ($fresh !== null) {
            if ($changed) {
                Events::emit(new ReportBodyUpdated($user, $fresh));
            }

            foreach ($this->mentionedUsers($user, $fresh, (string) $fresh->body) as $mentioned) {
                Events::emit(new MemberMentioned($user, $mentioned, $fresh, $fresh));
            }

            $report = $fresh;
        }

        return $report;
    }

    /**
     * Moves a report to another status and assigns its acceptor on a transition.
     *
     * The previous status is read before the update: the acceptor assignment
     * needs the old value.
     *
     * @param  mixed  $statusValue  the raw wire value: untrusted, so its
     *                              validation stays here (a 422, not a type error)
     */
    public function updateStatus(Report $report, ?User $user, mixed $statusValue): Report
    {
        if ($user === null || ! Abilities::allows($user, 'report', 'set_status', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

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

        $fresh = $report->fresh();

        if ($fresh !== null) {
            Events::emit(new ReportStatusChanged($user, $fresh, $previous, $target));
            $report = $fresh;
        }

        return $report;
    }

    /**
     * Sets the priority; unlike status there is no transition graph, so any
     * level is settable at any time.
     */
    public function updatePriority(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'assign_priority', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $validated = $request->validate([
            'priority' => ['required', Rule::enum(Priority::class)],
        ]);

        $previous = (string) $report->priority;

        $report->update(['priority' => $validated['priority']]);

        $changed = $report->wasChanged('priority');
        $fresh = $report->fresh();

        if ($fresh !== null) {
            if ($changed) {
                Events::emit(new ReportPriorityChanged($user, $fresh, $previous, $validated['priority']));
            }

            $report = $fresh;
        }

        return $report;
    }

    /**
     * Sets or clears the deadline: `present` but nullable, with any accepted
     * RFC3339 offset normalised to UTC before it touches storage.
     */
    public function updateDueAt(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'assign_due_at', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $validated = $request->validate([
            'due_at' => ['present', 'nullable', 'date'],
        ]);

        $previous = $report->due_at?->toISOString();
        $dueAt = self::parseDueAt($validated['due_at']);

        $report->update(['due_at' => $dueAt]);

        $changed = $report->wasChanged('due_at');
        $fresh = $report->fresh();

        if ($fresh !== null) {
            if ($changed) {
                Events::emit(new ReportDueAtChanged($user, $fresh, $previous, $dueAt?->toISOString()));
            }

            $report = $fresh;
        }

        return $report;
    }

    /**
     * Relocates the pin; own or developer+.
     */
    public function updatePin(Report $report, User $user, Request $request): Report
    {
        if (! Abilities::allows($user, 'report', 'move_pin', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $validated = $request->validate([
            'x' => ['required', 'numeric'],
            'y' => ['required', 'numeric'],
            'scroll_x' => ['nullable', 'numeric'],
            'scroll_y' => ['nullable', 'numeric'],
            'prefer_selector' => ['nullable', 'boolean'],
        ]);

        $report->update(['pin' => $validated]);

        $fresh = $report->fresh();

        if ($fresh !== null) {
            $report = $fresh;
        }

        return $report;
    }

    /**
     * Archives a report: the row, its media and its history stay, and a repeat call is a no-op.
     */
    public function delete(Report $report, User $user): void
    {
        $this->assertAllowed($user, Operation::DELETE, $report);

        if ($report->trashed()) {
            return;
        }

        $report->delete();

        Events::emit(new ReportArchived($user, $report));
    }

    /**
     * Returns an archived report to the working list; a live report is left as it is.
     */
    public function restore(Report $report, User $user): Report
    {
        $this->assertAllowed($user, Operation::DELETE, $report);

        if ($report->trashed()) {
            $report->restore();

            Events::emit(new ReportRestored($user, $report));
        }

        return $report->fresh() ?? $report;
    }

    /**
     * Removes a report for good: the snapshot and the row delete commit together, and
     * the media files go last so a failure cannot leave a surviving report without them.
     */
    public function purge(Report $report): void
    {
        $report->load(['screenshot', 'video', 'author']);

        $snapshot = [
            'title' => $report->title,
            'location' => $report->location,
            'url' => $report->url,
            'status' => $report->status,
            'author' => $report->author?->name,
        ];

        $screenshot = $report->screenshot?->path;
        $video = $report->video?->path;

        DB::connection('redline')->transaction(function () use ($report, $snapshot): void {
            // The rows are still reachable here; a query-builder update skips casts,
            // so the column holds raw JSON.
            $report->events()->update(['report_snapshot' => json_encode($snapshot)]);

            $report->forceDelete();
        });

        try {
            $this->storage->deleteScreenshot($screenshot);
            $this->storage->deleteVideo($video);
        } catch (Throwable $e) {
            SafeLog::warning('redline: purge left media behind ('.$report->id.'): '.$e::class);
        }

        Events::emit(new ReportDeleted(null, $report, $snapshot));
    }

    /**
     * The POST /report rule set; MCP maps the same ValidationException to its own error.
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
     * Parses an accepted timestamp into the UTC instant stored in the deadline
     * column; null passes through so "clear" stays a no-op.
     */
    public static function parseDueAt(mixed $dueAt): ?Carbon
    {
        return $dueAt === null ? null : Carbon::parse((string) $dueAt)->utc();
    }

    /**
     * The developer Claim action (noticed -> progress) records the actor as a
     * collaborator so the board shows who picked the report up. The author is
     * never a member and the assignment must never fail the status change.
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
     * Emails developers/admins (except the reporter) that a new report was
     * filed, skipping users who opted out; failures are swallowed.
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
