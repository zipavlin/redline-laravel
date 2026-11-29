<?php

namespace Zipavlin\Redline\Support;

use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

/**
 * The shared `{id, name, initials}` projection for a report's members, used by
 * the write endpoints and the read include so the two cannot drift. Ordered by
 * name then id, so equal names never reorder between calls.
 */
final class Members
{
    /**
     * Author excluded; reuses an eager-loaded relation, queries otherwise.
     *
     * @return array<int, array{id: string, name: string, initials: string}>
     */
    public static function forReport(Report $report): array
    {
        $users = $report->relationLoaded('members')
            ? $report->members
            : $report->members()->get();

        return self::fromUsers(
            collect($users)->reject(fn (User $user) => $report->isAuthoredBy($user->id)),
        );
    }

    /**
     * @param  iterable<int, User>  $users
     * @return array<int, array{id: string, name: string, initials: string}>
     */
    public static function fromUsers(iterable $users): array
    {
        return collect($users)
            ->sortBy([['name', 'asc'], ['id', 'asc']])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'initials' => $user->initials,
            ])
            ->values()
            ->all();
    }
}
