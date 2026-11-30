<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Support\Str;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class MembersAdded extends RedlineEvent
{
    public const TYPE = 'members_added';

    /**
     * @param  list<string>  $memberIds
     */
    public function __construct(
        User $actor,
        Report $report,
        public readonly array $memberIds,
    ) {
        parent::__construct($actor, $report);
    }

    public function context(): array
    {
        return ['user_ids' => $this->memberIds];
    }

    public function message(): string
    {
        $count = count($this->memberIds);

        return $this->actor->name.' added '.$count.' '.Str::plural('member', $count)
            .' to report '.$this->reportTitle();
    }
}
