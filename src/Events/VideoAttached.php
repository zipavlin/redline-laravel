<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Database\Eloquent\Model;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Models\Video;

final class VideoAttached extends RedlineEvent
{
    public const TYPE = 'video_attached';

    public function __construct(User $actor, public readonly Video $video, Report $report)
    {
        parent::__construct($actor, $report);
    }

    public function anchor(): Model
    {
        return $this->video;
    }

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' attached a video to report '.$this->reportTitle();
    }
}
