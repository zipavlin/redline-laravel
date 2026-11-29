<?php

namespace Zipavlin\Redline\Exceptions;

/**
 * A mutation behind a Feature the host has not enabled; still a 403 on HTTP.
 */
final class FeatureDisabled extends ForbiddenAction
{
    public function __construct()
    {
        parent::__construct('Feature disabled.');
    }
}
