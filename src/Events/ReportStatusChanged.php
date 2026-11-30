<?php

namespace Zipavlin\Redline\Events;

use Zipavlin\Redline\Enums\Status;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class ReportStatusChanged extends RedlineEvent
{
    public const TYPE = 'report_status_changed';

    public function __construct(
        User $actor,
        Report $report,
        public readonly Status $from,
        public readonly Status $to,
    ) {
        parent::__construct($actor, $report);
    }

    public function context(): array
    {
        return ['from' => $this->from->value, 'to' => $this->to->value];
    }

    public function message(): string
    {
        return $this->actor->name.' changed report '.$this->reportTitle()
            .' from '.$this->from->value.' to '.$this->to->value;
    }
}
