<?php

namespace Zipavlin\Redline\Events;

use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;

final class ReportDeleted extends RedlineEvent
{
    public const TYPE = 'report_deleted';

    /**
     * @param  array<string, mixed>  $snapshot  the report as it was before the delete
     */
    public function __construct(
        ?User $actor,
        Report $report,
        public readonly array $snapshot,
    ) {
        parent::__construct($actor, $report);
    }

    /**
     * The row is gone, so the stored row keeps no report anchor.
     */
    public function storedReportId(): ?string
    {
        return null;
    }

    public function context(): array
    {
        return $this->snapshot;
    }

    public function snapshot(): ?array
    {
        return $this->snapshot;
    }

    public function message(): string
    {
        return ($this->actor?->name ?? 'The purge command').' deleted report '.$this->reportTitle();
    }
}
