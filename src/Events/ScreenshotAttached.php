<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Database\Eloquent\Model;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\Screenshot;
use Zipavlin\Redline\Models\User;

final class ScreenshotAttached extends RedlineEvent
{
    public const TYPE = 'screenshot_attached';

    public function __construct(User $actor, public readonly Screenshot $screenshot, Report $report)
    {
        parent::__construct($actor, $report);
    }

    public function anchor(): Model
    {
        return $this->screenshot;
    }

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' attached a screenshot to report '.$this->reportTitle();
    }
}
