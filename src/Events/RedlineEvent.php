<?php

namespace Zipavlin\Redline\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Zipavlin\Redline\Enums\EventLevel;
use Zipavlin\Redline\Models\Event;
use Zipavlin\Redline\Models\Report;
use Zipavlin\Redline\Models\User;
use Zipavlin\Redline\Support\Events;

/**
 * The payload every Redline event carries: who acted, the report it belongs to,
 * the stored row, and the emit time. Dispatch waits for a host transaction to
 * commit.
 */
abstract class RedlineEvent implements ShouldDispatchAfterCommit
{
    /**
     * The persisted `redline_events` row, attached before any listener runs;
     * null when storage failed (the write and the dispatch still stand).
     */
    public ?Event $record = null;

    /**
     * The row's `created_at`, or the emit time when no row was stored.
     */
    public Carbon $created_at;

    /**
     * How much detail this event carries; see `Support\Events::LEVELS`.
     */
    public readonly EventLevel $level;

    public function __construct(
        public readonly ?User $actor,
        public readonly Report $report,
    ) {
        $this->created_at = Carbon::now();
        $this->level = Events::levelFor(static::TYPE);
    }

    /**
     * The row this event is anchored to in storage: the report, unless the event
     * names the comment or media row that changed.
     */
    public function anchor(): Model
    {
        return $this->report;
    }

    /**
     * The stored row's `report_id`; overridden to null by events whose report row is gone.
     */
    public function storedReportId(): ?string
    {
        return (string) $this->report->getKey();
    }

    /**
     * The stored row's `context`, built from the typed properties.
     *
     * @return array<string, mixed>
     */
    abstract public function context(): array;

    /**
     * The report as it was, when the event outlives the row it names.
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(): ?array
    {
        return null;
    }

    /**
     * A one-line summary a listener can show as-is.
     */
    abstract public function message(): string;

    protected function reportTitle(): string
    {
        return (string) ($this->snapshot()['title'] ?? $this->report->title);
    }
}
