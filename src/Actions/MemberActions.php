<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Zipavlin\Redline\Events\MembersAdded;
use Zipavlin\Redline\Events\MembersRemoved;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\Events;
use Zipavlin\Redline\Support\Members;

/**
 * The write side of the report-user pivot; both operations answer with the
 * report's full member projection so the client never has to refetch.
 */
class MemberActions extends Action
{
    /**
     * Additive and idempotent: re-posting an existing pair is a no-op, not a 409.
     */
    public function store(User $user, Request $request, Report $report): array
    {
        if (! Abilities::allows($user, 'report', 'assign_members', $report->author_id)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        // The author can never be a member; an author id is dropped like an
        // already-existing pair rather than rejected.
        $userIds = $this->withoutAuthor($report, $this->validatedUserIds($request));
        $this->assertUsersExist($userIds);

        // syncWithoutDetaching inserts only the missing pairs and leaves existing
        // ones untouched, so it is additive + idempotent without a unique-constraint
        // exception when a concurrent POST wins the race.
        $changes = $report->members()->syncWithoutDetaching($userIds);
        // Drops any pre-loaded relation copy so the returned projection reads
        // fresh pairs, never a stale in-memory list.
        $report->unsetRelation('members');

        $members = Members::forReport($report);

        if ($changes['attached'] !== []) {
            Events::emit(new MembersAdded($user, $report, array_values($changes['attached'])));
        }

        return $members;
    }

    /**
     * Removes the given pairs; removing a missing pair is a no-op, matching store().
     */
    public function destroy(User $user, Request $request, Report $report): array
    {
        $userIds = $this->validatedUserIds($request);

        if (! Abilities::allows($user, 'report', 'assign_members', $report->author_id)
            && ! Abilities::isSelfRemoval($user, $userIds)) {
            throw new ForbiddenAction;
        }

        $this->assertWritable($report);

        $existingIds = $report->members()->whereKey($userIds)->pluck('id')->all();

        $report->members()->detach($userIds);
        $report->unsetRelation('members');

        $members = Members::forReport($report);

        if ($existingIds !== []) {
            Events::emit(new MembersRemoved($user, $report, $existingIds));
        }

        return $members;
    }

    /**
     * Drops the author from an incoming id list; posting the author is a no-op,
     * never a validation error.
     *
     * @param  array<int, string>  $userIds
     * @return array<int, string>
     */
    private function withoutAuthor(Report $report, array $userIds): array
    {
        return array_values(array_filter(
            $userIds,
            fn (string $userId) => ! $report->isAuthoredBy($userId),
        ));
    }

    /**
     * Validated, de-duplicated `user_ids` payload (required, non-empty string list).
     *
     * @return array<int, string>
     */
    private function validatedUserIds(Request $request): array
    {
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1', 'max:100'],
            'user_ids.*' => ['string', 'max:255'],
        ]);

        return array_values(array_unique($validated['user_ids']));
    }

    /**
     * Rejects the whole request when any id is not an eligible member; a partial
     * attach would hide a client bug.
     *
     * @param  array<int, string>  $userIds
     */
    private function assertUsersExist(array $userIds): void
    {
        $knownIds = app(User::class)
            ->whereIn('id', $userIds)
            ->whereEligibleMember()
            ->pluck('id')
            ->all();

        if (array_diff($userIds, $knownIds) !== []) {
            abort(422, 'One or more user ids are unknown.');
        }
    }
}
