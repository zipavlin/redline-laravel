<?php

namespace Zipavlin\Redline\Events;

/**
 * A report came back to the working list.
 */
final class ReportRestored extends RedlineEvent
{
    public const TYPE = 'report_restored';

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' restored report '.$this->reportTitle();
    }
}
