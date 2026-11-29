<?php

namespace Zipavlin\Redline\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A `datetime` cast for columns that store a UTC wall clock with no offset.
 *
 * Laravel's built-in date cast parses a naive database string with no timezone,
 * which resolves it in the host's `app.timezone` and serializes a shifted instant
 * on a non-UTC host. This cast pins both directions to UTC.
 *
 * @implements CastsAttributes<?Carbon, \DateTimeInterface|string|null>
 */
class UtcDateTime implements CastsAttributes
{
    /**
     * Read the stored naive-UTC string as the UTC instant it represents: without
     * the explicit timezone Carbon resolves it in the PHP default timezone.
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::createFromFormat($model->getDateFormat(), $value, 'UTC');
    }

    /**
     * Normalize any incoming instant to UTC before storage. A naive string is read
     * AS UTC (the column's contract); an ISO string carrying its own offset still
     * wins.
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value, 'UTC')->utc()->format($model->getDateFormat());
    }
}
