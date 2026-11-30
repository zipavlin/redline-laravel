<?php

namespace Zipavlin\Redline\Events;

use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class ReportPriorityChanged extends RedlineEvent
{
    public const TYPE = 'report_priority_changed';

    public function __construct(
        User $actor,
        Report $report,
        public readonly string $from,
        public readonly string $to,
    ) {
        parent::__construct($actor, $report);
    }

    public function context(): array
    {
        return ['from' => $this->from, 'to' => $this->to];
    }

    public function message(): string
    {
        return $this->actor->name.' changed the priority of report '.$this->reportTitle()
            .' from '.$this->from.' to '.$this->to;
    }
}
