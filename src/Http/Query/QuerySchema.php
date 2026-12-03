<?php

namespace Zipavlin\Redline\Http\Query;

use Illuminate\Database\Eloquent\Builder;

/**
 * A resource's whitelist for the query grammar - the targets and operators ResourceQuery accepts.
 *
 * Wire format, the invariants a caller cannot infer from this class:
 * - `filter[status]` takes a group or a concrete status: unresolved covers new/noticed/progress,
 *   resolved covers resolved/done, done is only done - so `=resolved` is a superset of `=done`.
 * - `filter[archived]` is the report archive's two-state target: absent or `=0` leaves the
 *   live-only default scope, `=1` switches to archived rows. Any other operator or value is
 *   a 422, never a silent widening.
 * - Aggregates live on `/aggregate`, never on index(): the row response type must not change with
 *   `filter[status]`, and the report tab counts must ignore it so the tabs do not jump.
 * - An explicit `paginate[per_page]` is capped at 100; omitting it returns every matching row.
 * - One constraint per (target, operator) pair - a repeat keeps only the last. Filters are
 *   AND-combined only, so there is no cross-target OR.
 *
 * @see ResourceQuery entry point (<Model>::resourceQuery()), parsing + validation + apply
 * @see FilterField, IncludeField, AggregateField  per-target declarations
 */
final class QuerySchema
{
    /**
     * @param  array<string, FilterField>  $filters  keyed by the public filter target name (e.g. 'status', 'author', 'author.id')
     * @param  array<int, string>  $sortable  public attribute names sortable via sort[<name>]
     * @param  array<string, IncludeField>  $includable  keyed by the public include[] target name (e.g. 'author', 'comments')
     * @param  array<string, AggregateField>  $aggregates  keyed by the public aggregate target name
     * @param  array<string, string>  $defaultSort  column => 'asc'|'desc', applied when the caller sends no sort[] at all
     * @param  array<string, string>  $sortExpressions  public sort target => raw SQL fragment used in place of a plain
     *                                                  column. Lets an enum column sort by its semantic order rather
     *                                                  than lexically (e.g. `priority`: `CASE priority WHEN ... END`).
     *                                                  The target must still be whitelisted in $sortable.
     * @param  array<int, string>  $additionalBaseFields  extra columns serialized on every grammar row in addition to
     *                                                    the canonical `id`/`status`/`created_at` (e.g. a report's
     *                                                    `priority`). Only for always-present fields; anything
     *                                                    include-gated belongs in $includable.
     * @param  array<int, string>  $sortNullsLast  sortable targets that must put an unset/NULL value LAST in both
     *                                             directions (e.g. a report's `due_at` - a missing deadline is never
     *                                             the most urgent). SQLite and MySQL disagree on where a plain
     *                                             ORDER BY places NULLs, so ResourceQuery emits an explicit leading
     *                                             `(<col> IS NULL) ASC` co-term instead of relying on driver defaults.
     * @param  (\Closure(Builder, ResourceQuery): void)|null  $baseQuery  constraint applied to every builder this schema
     *                                                                    produces (list, aggregate, count buckets) ahead of the
     *                                                                    caller's filters - for rows nobody should see. Not a model
     *                                                                    global scope, so findOrFail() paths still reach those rows.
     */
    public function __construct(
        public readonly array $filters,
        public readonly array $sortable,
        public readonly array $includable,
        public readonly array $aggregates = [],
        public readonly array $defaultSort = [],
        public readonly array $sortExpressions = [],
        public readonly array $additionalBaseFields = [],
        public readonly array $sortNullsLast = [],
        public readonly ?\Closure $baseQuery = null,
    ) {}

    /**
     * The FilterField for a `<target>[.<attribute>]` key; the qualified entry wins, then
     * the bare target, which is what makes "bare relation == its primary key" work.
     */
    public function filterFor(string $target, ?string $attribute): ?FilterField
    {
        if ($attribute !== null && isset($this->filters["{$target}.{$attribute}"])) {
            return $this->filters["{$target}.{$attribute}"];
        }

        return $this->filters[$target] ?? null;
    }
}
