<?php

namespace Zipavlin\Redline\Events;

/**
 * A report left the working list but stayed readable.
 */
final class ReportArchived extends RedlineEvent
{
    public const TYPE = 'report_archived';

    public function context(): array
    {
        return [];
    }

    public function message(): string
    {
        return $this->actor->name.' archived report '.$this->reportTitle();
    }
}
