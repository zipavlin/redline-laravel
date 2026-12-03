<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Exceptions\FeatureDisabled;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Event;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;
use Zipavlin\Redline\Support\Abilities;
use Zipavlin\Redline\Support\CallerResolver;
use Zipavlin\Redline\Support\Mentions;

/**
 * Base of the Actions layer, shared by the HTTP controllers and the MCP tools;
 * failures are package exceptions the framework renders as 403/404 and a tool
 * maps to its own errors.
 */
abstract class Action
{
    /**
     * Refuses a null caller like one without the operation, before the model layer.
     */
    protected function assertAllowed(?User $user, Operation $operation, null|Comment|Report $model = null): void
    {
        if ($user === null || ! $user->can($operation, $model)) {
            throw new ForbiddenAction;
        }
    }

    /**
     * Refuses any write against an archived report, whatever the caller may otherwise do.
     */
    protected function assertWritable(Report $report): void
    {
        if (! Abilities::isWritable($report)) {
            throw new ForbiddenAction;
        }
    }

    /**
     * Refuses a feature the host has not enabled, before any authorization or validation.
     */
    protected function assertFeature(Feature $feature): void
    {
        if (! in_array($feature, Feature::enabled(), true)) {
            throw new FeatureDisabled;
        }
    }

    /**
     * A row addressed through the wrong parent is a routing-shape 404, distinct
     * from an authorization refusal.
     */
    protected function assertRelationship(Report|Screenshot $parent, Comment|Screenshot|Video $child): void
    {
        if ($child->report_id !== $parent->id) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * The redline user behind a request, or null; only a redline User answers the gates.
     */
    protected function requestUser(Request $request): ?User
    {
        return CallerResolver::find($request);
    }

    /**
     * The users a body newly mentions: the actor, ids with no user behind them,
     * and anyone who could not be a member are dropped, and anyone the subject's
     * stored events already name is not named twice.
     *
     * @return list<User>
     */
    protected function mentionedUsers(User $actor, Report|Comment $subject, string $body): array
    {
        if (! in_array(Feature::EVENTS, Feature::enabled(), true)) {
            return [];
        }

        $ids = array_values(array_diff(Mentions::from($body), [(string) $actor->id]));

        if ($ids === []) {
            return [];
        }

        $known = app(User::class)->whereIn('id', $ids)->whereEligibleMember()->get()
            ->keyBy(fn (User $user): string => (string) $user->id);

        $stored = Event::query()
            ->where('type', MemberMentioned::TYPE)
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey())
            ->get(['context'])
            ->map(fn (Event $event): mixed => $event->context['user_id'] ?? null)
            ->all();

        $users = [];

        foreach ($ids as $id) {
            if ($known->has($id) && ! in_array($id, $stored, true)) {
                $users[] = $known->get($id);
            }
        }

        return $users;
    }
}
