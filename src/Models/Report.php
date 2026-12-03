<?php

namespace Zipavlin\Redline\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Zipavlin\Redline\Enums\Priority;
use Zipavlin\Redline\Enums\QueryOperator;
use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Http\Query\AggregateField;
use Zipavlin\Redline\Http\Query\FilterField;
use Zipavlin\Redline\Http\Query\IncludeField;
use Zipavlin\Redline\Http\Query\QuerySchema;
use Zipavlin\Redline\Http\Query\ResourceQuery;
use Zipavlin\Redline\Models\Casts\UtcDateTime;
use Zipavlin\Redline\Models\Concerns\HasQuerySchema;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Members;
use Zipavlin\Redline\Support\SystemData;

class Report extends Model
{
    use HasQuerySchema;
    use HasUuids;
    use SoftDeletes;

    protected $connection = 'redline';

    protected $table = 'redline_reports';

    protected $fillable = [
        'id',
        'status',
        'priority',
        'due_at',
        'author_id',
        'url',
        'location',
        'body',
        'pin',
        'element',
        'system',
    ];

    protected $casts = [
        'pin' => 'array',
        'system' => 'array',
        // The column holds a naive UTC wall clock; see UtcDateTime. The built-in
        // 'datetime' cast reads it in the host's app.timezone and shifts the
        // serialized instant on any non-UTC host.
        'due_at' => UtcDateTime::class,
        // Declared so the trait's default 'datetime' cast does not win; see due_at.
        'deleted_at' => UtcDateTime::class,
    ];

    /**
     * A short title from the body's first non-empty line, tags stripped and limited
     * to 60 chars. Deliberately not in $appends - derived fields are include-gated
     * (`include[title]`).
     */
    public function getTitleAttribute(): string
    {
        $first = strtok((string) strip_tags((string) $this->body), "\n") ?: '';
        $first = trim($first);

        return str($first)->limit(60)->toString();
    }

    /**
     * Serialize without `system`: the developer-gated include is its only read
     * surface, and fail-closed means a surface that forgets to fetch it shows
     * nothing.
     */
    public function toArray(): array
    {
        $array = parent::toArray();

        unset($array['system']);

        return $array;
    }

    /**
     * The target set for the caller's role, narrowed by the lifecycle chain.
     *
     * @return Status[]
     */
    public function allowedStatusTargets(User $user): array
    {
        $from = Status::from($this->status);

        return array_values(array_filter(
            Abilities::statusTargets($user),
            fn (Status $to) => $from->canTransitionTo($to),
        ));
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    public function screenshot(): HasOne
    {
        return $this->hasOne(Screenshot::class, 'report_id');
    }

    public function video(): HasOne
    {
        return $this->hasOne(Video::class, 'report_id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class, 'report_id')->orderBy('created_at');
    }

    public function events(): HasMany
    {
        return $this->hasMany(Event::class, 'report_id')->orderBy('created_at');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'redline_members', 'report_id', 'user_id');
    }

    /**
     * The author is never a member; this predicate is shared by the read
     * projection (Support\Members::forReport()) and the write side.
     */
    public function isAuthoredBy(string $userId): bool
    {
        return $this->author_id !== null && $userId === $this->author_id;
    }

    public static function querySchema(): QuerySchema
    {
        return new QuerySchema(
            filters: [
                // `status` takes a group (unresolved/resolved) or a concrete value;
                // reused verbatim by aggregate()'s bucketed counts.
                'status' => new FilterField(
                    operators: QueryOperator::string(),
                    // Expanded at parse time so an unknown status feeds the
                    // collect-all-errors bag instead of throwing mid-apply.
                    resolver: function (Builder $query, string $operator, mixed $value): void {
                        $query->whereIn('status', $value);
                    },
                    normalize: function (mixed $value, string $operator, array &$errors): mixed {
                        $values = $operator === 'in' ? ResourceQuery::splitList($value) : [$value];
                        $resolved = [];

                        foreach ($values as $v) {
                            $expanded = match ($v) {
                                'unresolved' => Status::openValues(),
                                'resolved' => Status::closedValues(),
                                default => Status::tryFrom($v) ? [$v] : null,
                            };

                            if ($expanded === null) {
                                $errors['filter.status'] = ["Unknown status or status group [{$v}]."];

                                return null;
                            }

                            $resolved = [...$resolved, ...$expanded];
                        }

                        return array_values(array_unique($resolved));
                    },
                ),
                // Closed-enum filter, concrete values only - each is validated against
                // Priority at parse time and an unknown one lands in the
                // collect-all-errors bag as `filter.priority` (422). Column-based
                // (rather than a whereIn resolver like `status`) so `:not`/`:not_in`
                // negate a single value/row as expected.
                'priority' => new FilterField(
                    operators: QueryOperator::string(),
                    column: 'priority',
                    normalize: function (mixed $value, string $operator, array &$errors): mixed {
                        if (in_array($operator, [QueryOperator::NULL->value, QueryOperator::NOT_NULL->value], true)) {
                            return $value;
                        }

                        $multiple = in_array($operator, [QueryOperator::IN->value, QueryOperator::NOT_IN->value], true);
                        $values = $multiple ? ResourceQuery::splitList($value) : [$value];

                        foreach ($values as $v) {
                            if (Priority::tryFrom((string) $v) === null) {
                                $errors['filter.priority'] = ["Unknown priority value [{$v}]."];

                                return null;
                            }
                        }

                        return $multiple ? array_values(array_unique($values)) : $value;
                    },
                ),
                // Closed-enum filter over the triage deadline state, not the raw
                // column: `due` is derived against now(), so it resolves to a
                // predicate. Urgency states only match open statuses; `none` is the
                // undated state whatever the status. An unknown value feeds the
                // collect-all-errors bag as `filter.due` (422).
                'due' => new FilterField(
                    operators: [QueryOperator::EQ],
                    normalize: function (mixed $value, string $operator, array &$errors): mixed {
                        $normalized = match ((string) $value) {
                            'overdue', 'due_soon', 'none' => (string) $value,
                            default => null,
                        };

                        if ($normalized === null) {
                            $errors['filter.due'] = ["Unknown due value [{$value}]. Use [overdue], [due_soon] or [none]."];
                        }

                        return $normalized;
                    },
                    resolver: function (Builder $query, string $operator, mixed $value): void {
                        // `none` is deliberately NOT status-scoped: a report with no
                        // deadline is simply undated whatever its status, so return
                        // before the open-status scoping below applies.
                        if ($value === 'none') {
                            $query->whereNull('due_at');

                            return;
                        }

                        // Compare against UTC explicitly: due_at is stored in UTC, so
                        // the wall clock now() would otherwise bind in the host's app
                        // timezone and shift the overdue/due-soon boundary.
                        $now = now()->utc();

                        $query->whereNotNull('due_at')->whereIn('status', Status::openValues());

                        if ($value === 'overdue') {
                            $query->where('due_at', '<', $now);

                            return;
                        }

                        $query->where('due_at', '>=', $now)->where('due_at', '<', $now->copy()->addDay());
                    },
                ),
                'body' => new FilterField(operators: QueryOperator::string(), column: 'body'),
                'url' => new FilterField(operators: QueryOperator::string(), column: 'url'),
                'created_at' => new FilterField(operators: QueryOperator::date(), column: 'created_at'),
                'due_at' => new FilterField(operators: QueryOperator::date(), column: 'due_at'),
                'location' => new FilterField(operators: QueryOperator::string(), column: 'location'),
                // Relation filter over the FK, with `filter[author.name:like]` delegated
                // to User's schema. Only `name` is reachable here even though User
                // exposes email/role/status for its own endpoint - see
                // FilterField::$relatedFilters.
                'author' => new FilterField(
                    operators: QueryOperator::relation(),
                    relation: 'author',
                    relationColumn: 'id',
                    relatedSchema: fn () => User::querySchema(),
                    relatedFilters: ['name'],
                ),
                // Relation filter over the member pivot; `:not`/`:not_in` negate the
                // whole membership predicate (see FilterField::apply()). No
                // relatedSchema on purpose: the mechanism cannot reach an attribute
                // on a model reached THROUGH a pivot, so `filter[member.name:like]`
                // stays unsupported and 422s instead of silently widening.
                'member' => new FilterField(
                    operators: QueryOperator::relation(),
                    relation: 'members',
                    relationColumn: 'id',
                ),
                // Virtual OR-field over body and location.
                'search' => new FilterField(
                    operators: [QueryOperator::LIKE],
                    resolver: function (Builder $query, string $operator, mixed $value): void {
                        $needle = '%'.$value.'%';
                        $query->where(fn (Builder $inner) => $inner
                            ->where('body', 'like', $needle)
                            ->orWhere('location', 'like', $needle));
                    },
                ),
                'mine' => new FilterField(
                    operators: [QueryOperator::EQ],
                    resolver: function (Builder $query, string $operator, mixed $value, ResourceQuery $rq): void {
                        if (FilterField::truthy($value)) {
                            $query->where('author_id', $rq->user()?->id);
                        }
                    },
                ),
                // Two-state archive affordance: absent or `=0` leaves the default
                // live-only scope in place, `=1` asks for archived rows only. Any
                // other operator or value is a 422, never a silent widening.
                'archived' => new FilterField(
                    operators: [QueryOperator::EQ],
                    normalize: function (mixed $value, string $operator, array &$errors): mixed {
                        $normalized = is_scalar($value) ? (string) $value : '';

                        if (! in_array($normalized, ['0', '1'], true)) {
                            $shown = is_scalar($value) ? $normalized : gettype($value);
                            $errors['filter.archived'] = ["Unknown archived value [{$shown}]. Use [0] or [1]."];

                            return null;
                        }

                        return $normalized;
                    },
                    resolver: function (Builder $query, string $operator, mixed $value): void {
                        if ($value === '1') {
                            $query->onlyTrashed();
                        }
                    },
                ),

                // Existence filters: `=1`/`true` -> has(), `=0`/`false` ->
                // doesntHave(); anything else 422s rather than silently not filtering.
                // FilterFields are AND-combined, so both `screenshot` and `video` at 1
                // means "has both" - "has any media" is not expressible in one call.
                // `path` stays an internal detail, so media are existence-only, and
                // FilterField::apply() needs no relatedSchema for EXISTS.
                'screenshot' => new FilterField(operators: [QueryOperator::EXISTS], relation: 'screenshot'),
                'video' => new FilterField(operators: [QueryOperator::EXISTS], relation: 'video'),
                'comments' => new FilterField(operators: [QueryOperator::EXISTS], relation: 'comments'),
            ],
            sortable: ['created_at', 'status', 'location', 'priority', 'due_at'],
            includable: [
                'title' => new IncludeField(column: 'title'),
                'body' => new IncludeField(column: 'body'),
                'pin' => new IncludeField(column: 'pin'),
                'element' => new IncludeField(column: 'element'),
                'url' => new IncludeField(column: 'url'),
                'location' => new IncludeField(column: 'location'),
                // Developer-only, and user_agent is always stripped regardless of what
                // was asked for - a privacy rule independent of include[]. The gate is
                // the seam's system predicate (the one SystemData delegates to), so the
                // role decision has one owner here and in the write responses.
                'system' => new IncludeField(
                    gate: fn (?User $user) => Abilities::canViewSystem($user),
                    resolver: fn (Report $report, array $attributes, ?User $user): ?array => SystemData::forViewer($user, $report->system),
                ),
                'author' => new IncludeField(
                    relation: 'author',
                    attributes: ['id', 'name', 'email'],
                    default: ['id', 'name'],
                ),
                'members' => new IncludeField(
                    relation: 'members',
                    operators: [QueryOperator::COUNT, QueryOperator::EXISTS],
                    eagerLoad: ['members:id,name'],
                    resolver: fn (Report $report): ?array => $report->relationLoaded('members')
                        ? Members::forReport($report)
                        : null,
                ),
                // `url` reads Screenshot::$report_id and $id, so both must be selected
                // regardless of the requested attribute list.
                'screenshot' => new IncludeField(
                    relation: 'screenshot',
                    operators: [QueryOperator::EXISTS],
                    attributes: ['id', 'url'],
                    needs: ['url' => ['report_id', 'id']],
                ),
                'video' => new IncludeField(
                    relation: 'video',
                    operators: [QueryOperator::EXISTS],
                    attributes: ['id', 'url'],
                    needs: ['url' => ['report_id', 'id']],
                ),
                // No per-attribute selection: each comment's shape (including its
                // nested author snippet) is fixed, so this needs its own eager-load
                // spec - the generic attrs-derived one cannot express `comments.author`.
                'comments' => new IncludeField(
                    relation: 'comments',
                    operators: [QueryOperator::COUNT, QueryOperator::EXISTS],
                    eagerLoad: ['comments.author:id,name'],
                    resolver: function (Report $report): ?array {
                        if (! $report->relationLoaded('comments')) {
                            return null;
                        }

                        return $report->comments->map(fn (Comment $comment) => [
                            'id' => $comment->id,
                            'body' => $comment->body,
                            'created_at' => $comment->created_at,
                            'author' => $comment->author ? ['id' => $comment->author->id, 'name' => $comment->author->name] : null,
                        ])->all();
                    },
                ),
            ],
            // The `id` tiebreaker is load-bearing, not decorative: `created_at` alone
            // is not a total order (rows created in a tight loop can share a
            // timestamp), so pagination pages can otherwise legitimately overlap or
            // skip rows between requests.
            aggregates: [
                'status' => new AggregateField(operators: [QueryOperator::COUNT], column: 'status'),
                'priority' => new AggregateField(operators: [QueryOperator::COUNT], column: 'priority'),
                'location' => new AggregateField(
                    operators: [QueryOperator::COUNT, QueryOperator::UNIQUE],
                    column: 'location',
                    uniqueResolver: function (Builder $baseQuery): array {
                        return (clone $baseQuery)->whereNotNull('location')
                            ->distinct()->orderBy('location')->pluck('location')->all();
                    },
                ),
                // `author:count` (no value list) counts rows grouped by author_id -
                // { "<author-uuid>": count }.
                'author' => new AggregateField(
                    operators: [QueryOperator::COUNT, QueryOperator::UNIQUE],
                    column: 'author_id',
                    uniqueResolver: function (Builder $baseQuery): array {
                        $ids = (clone $baseQuery)->whereNotNull('author_id')->distinct()->pluck('author_id');

                        return app(User::class)->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
                            ->map(fn (User $user) => ['id' => $user->id, 'name' => $user->name])
                            ->all();
                    },
                ),
            ],
            defaultSort: ['created_at' => 'desc', 'id' => 'desc'],
            // Enum-ordered, not lexical: descending must put critical first. The
            // CASE fragment mirrors Priority's declaration order, with `normal` (1)
            // as the fallback for any unrecognised stored value.
            sortExpressions: [
                'priority' => "CASE priority WHEN 'low' THEN 0 WHEN 'normal' THEN 1 WHEN 'high' THEN 2 WHEN 'critical' THEN 3 ELSE 1 END",
            ],
            // `priority`, `due_at` and `deleted_at` are part of the report's base row, not include-gated.
            additionalBaseFields: ['priority', 'due_at', 'deleted_at'],
            // A missing deadline must never sort before a real one; see applySort().
            sortNullsLast: ['due_at'],
        );
    }
}
