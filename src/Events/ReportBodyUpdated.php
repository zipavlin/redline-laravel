<?php

namespace Zipavlin\Redline\Events;

final class ReportBodyUpdated extends RedlineEvent
{
    public const TYPE = 'report_body_updated';

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' updated the body of report '.$this->reportTitle();
    }
}
