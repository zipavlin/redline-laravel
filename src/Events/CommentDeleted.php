<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Database\Eloquent\Model;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class CommentDeleted extends RedlineEvent
{
    public const TYPE = 'comment_deleted';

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
        return $this->actor->name.' deleted a comment on report '.$this->reportTitle();
    }
}
