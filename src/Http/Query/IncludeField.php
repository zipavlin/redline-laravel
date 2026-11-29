<?php

namespace Zipavlin\Redline\Http\Query;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Zipavlin\Redline\Enums\QueryCapability;
use Zipavlin\Redline\Enums\QueryOperator;
use Zipavlin\Redline\Models\User;

/**
 * One include[] target in a resource's {@see QuerySchema} - a plain attribute, a relation,
 * or a relation with a projection operator (`comments:count`, `screenshot:exists`).
 *
 * $needs carries accessor dependencies (requesting `author`'s `initials` without `name`
 * 500s), and the join key is always injected because a trimmed select that omits it
 * silently nulls every row - see ResourceQuery::joinKeyFor().
 */
final class IncludeField
{
    /**
     * @param  string|null  $column  plain model attribute to read for the bare form (columns and accessors alike).
     * @param  string|null  $relation  Eloquent relation method name, when this include exposes a related model.
     * @param  array<int, QueryOperator>  $operators  non-bare forms allowed - COUNT and/or EXISTS; empty means bare-only.
     * @param  array<int, string>  $attributes  allowed field-list entries; empty means no field-list support
     *                                          (load the whole related model via $eagerLoad).
     * @param  array<int, string>  $default  attributes returned for the bare form; falls back to $attributes.
     * @param  array<string, array<int, string>>  $needs  extra columns each attribute requires (accessor dependencies).
     * @param  string|null  $ownerKey  override the auto-derived join key (see ResourceQuery::joinKeyFor()).
     * @param  array<int, string>|null  $eagerLoad  verbatim with()-spec entries, bypassing generic derivation.
     * @param  (\Closure(?User): bool)|null  $gate  whether this include is available; false silently omits it.
     * @param  (\Closure(Model, array, ?User): mixed)|null  $resolver  custom value for the bare form; count/exists
     *                                                                 stay generic even when a resolver is set.
     * @param  bool  $gateErrors  when true a denied $gate is a 422 rather than a silent omission - for fields whose
     *                            absence would mislead, like `email`.
     */
    public function __construct(
        public readonly ?string $column = null,
        public readonly ?string $relation = null,
        public readonly array $operators = [],
        public readonly array $attributes = [],
        public readonly array $default = [],
        public readonly array $needs = [],
        public readonly ?string $ownerKey = null,
        public readonly ?array $eagerLoad = null,
        public readonly ?\Closure $gate = null,
        public readonly ?\Closure $resolver = null,
        public readonly bool $gateErrors = false,
    ) {
        foreach ($this->operators as $operator) {
            if (! $operator->validFor(QueryCapability::INCLUDE)) {
                throw new InvalidArgumentException(
                    'IncludeField operators must be QueryOperator::COUNT or QueryOperator::EXISTS, got '.$operator->name.'.',
                );
            }
        }
    }

    /** Attributes actually in play for one parsed include entry. */
    public function attributesFor(array $requested): array
    {
        if ($requested !== []) {
            return $requested;
        }

        return $this->default !== [] ? $this->default : $this->attributes;
    }

    /** Compute one row's value; the projection forms read the dynamic `{relation}_count`/`{relation}_exists`. */
    public function value(Model $model, ?string $operator, array $requested, ?User $user = null): mixed
    {
        if ($operator === 'count') {
            return (int) ($model->getAttribute("{$this->relation}_count") ?? 0);
        }

        if ($operator === 'exists') {
            return (bool) $model->getAttribute("{$this->relation}_exists");
        }

        if ($this->resolver) {
            return ($this->resolver)($model, $this->attributesFor($requested), $user);
        }

        if ($this->relation) {
            return $this->relationValue($model, $this->attributesFor($requested));
        }

        return $model->getAttribute($this->column);
    }

    private function relationValue(Model $model, array $attrs): mixed
    {
        if (! $model->relationLoaded($this->relation)) {
            return null;
        }

        $related = $model->getRelation($this->relation);

        if ($related instanceof Model) {
            return $this->pluck($related, $attrs);
        }

        if (is_iterable($related)) {
            $rows = collect($related)->map(fn (Model $row) => $this->pluck($row, $attrs))->all();

            return $rows === [] ? null : $rows;
        }

        return null;
    }

    private function pluck(Model $related, array $attrs): array
    {
        $out = [];

        foreach ($attrs as $attr) {
            $out[$attr] = $related->getAttribute($attr);
        }

        return $out;
    }
}
