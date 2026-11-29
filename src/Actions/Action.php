<?php

namespace Zipavlin\Redline\Actions;

use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Enums\Operation;
use Zipavlin\Redline\Exceptions\FeatureDisabled;
use Zipavlin\Redline\Exceptions\ForbiddenAction;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;
use Zipavlin\Redline\Support\CallerResolver;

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
}
