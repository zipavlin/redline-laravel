<?php

namespace Zipavlin\Redline\Events;

final class ReportCreated extends RedlineEvent
{
    public const TYPE = 'report_created';

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' created report '.$this->reportTitle();
    }
}
