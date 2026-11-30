<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Database\Eloquent\Model;
use Zipavlin\Redline\Models\Comment;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class MemberMentioned extends RedlineEvent
{
    public const TYPE = 'member_mentioned';

    /**
     * 'report' when the report body names the person, 'comment' when a comment body does.
     */
    public readonly string $subjectType;

    public function __construct(
        User $actor,
        public readonly User $mentioned,
        public readonly Report|Comment $subject,
        Report $report,
    ) {
        parent::__construct($actor, $report);

        $this->subjectType = $subject instanceof Comment ? 'comment' : 'report';
    }

    public function anchor(): Model
    {
        return $this->subject;
    }

    public function context(): array
    {
        return ['user_id' => $this->mentioned->id];
    }

    public function message(): string
    {
        $where = $this->subjectType === 'comment' ? 'in a comment on report ' : 'in report ';

        return $this->actor->name.' mentioned '.$this->mentioned->name.' '.$where.$this->reportTitle();
    }
}
