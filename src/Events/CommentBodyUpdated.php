<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Database\Eloquent\Model;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class CommentBodyUpdated extends RedlineEvent
{
    public const TYPE = 'comment_body_updated';

    public function __construct(User $actor, public readonly Comment $comment, Report $report)
    {
        parent::__construct($actor, $report);
    }

    public function anchor(): Model
    {
        return $this->comment;
    }

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' edited a comment on report '.$this->reportTitle();
    }
}
