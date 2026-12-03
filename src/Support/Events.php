<?php

namespace Zipavlin\Redline\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use Zipavlin\Redline\Enums\EventLevel;
use Zipavlin\Redline\Enums\Feature;
use Zipavlin\Redline\Events\CommentBodyUpdated;
use Zipavlin\Redline\Events\CommentCreated;
use Zipavlin\Redline\Events\CommentDeleted;
use Zipavlin\Redline\Events\MemberMentioned;
use Zipavlin\Redline\Events\MembersAdded;
use Zipavlin\Redline\Events\MembersRemoved;
use Zipavlin\Redline\Events\RedlineEvent;
use Zipavlin\Redline\Events\ReportArchived;
use Zipavlin\Redline\Events\ReportBodyUpdated;
use Zipavlin\Redline\Events\ReportCreated;
use Zipavlin\Redline\Events\ReportDeleted;
use Zipavlin\Redline\Events\ReportDueAtChanged;
use Zipavlin\Redline\Events\ReportPriorityChanged;
use Zipavlin\Redline\Events\ReportRestored;
use Zipavlin\Redline\Events\ReportStatusChanged;
use Zipavlin\Redline\Events\ScreenshotAttached;
use Zipavlin\Redline\Events\VideoAttached;
use Zipavlin\Redline\Models\Event as StoredEvent;

/**
 * The single emit seam: the only feature gate, and the durable row a listener
 * can read alongside the event.
 */
class Events
{
    /**
     * Every event type and its level, quietest first.
     *
     * @var array<string, EventLevel>
     */
    public const LEVELS = [
        ReportStatusChanged::TYPE => EventLevel::KEY,
        ReportPriorityChanged::TYPE => EventLevel::KEY,
        ReportDueAtChanged::TYPE => EventLevel::KEY,
        ReportDeleted::TYPE => EventLevel::KEY,
        ReportArchived::TYPE => EventLevel::KEY,
        ReportRestored::TYPE => EventLevel::KEY,
        MemberMentioned::TYPE => EventLevel::PEOPLE,
        MembersAdded::TYPE => EventLevel::PEOPLE,
        MembersRemoved::TYPE => EventLevel::PEOPLE,
        ReportBodyUpdated::TYPE => EventLevel::CONTENT,
        CommentBodyUpdated::TYPE => EventLevel::CONTENT,
        CommentDeleted::TYPE => EventLevel::CONTENT,
        ScreenshotAttached::TYPE => EventLevel::CONTENT,
        VideoAttached::TYPE => EventLevel::CONTENT,
        ReportCreated::TYPE => EventLevel::EVERYTHING,
        CommentCreated::TYPE => EventLevel::EVERYTHING,
    ];

    public static function levelFor(string $type): EventLevel
    {
        return self::LEVELS[$type] ?? throw new InvalidArgumentException("Unknown event type '{$type}'.");
    }

    /**
     * The stored types at or below a level, quietest first.
     *
     * @return list<string>
     */
    public static function typesUpTo(int|EventLevel $level): array
    {
        $max = $level instanceof EventLevel
            ? $level
            : EventLevel::tryFrom($level) ?? throw new InvalidArgumentException("Unknown event level '{$level}'.");

        return array_keys(array_filter(
            self::LEVELS,
            fn (EventLevel $entry): bool => $entry->value <= $max->value,
        ));
    }

    public static function emit(RedlineEvent $event): void
    {
        if (! in_array(Feature::EVENTS, Feature::enabled(), true)) {
            return;
        }

        self::store($event);

        try {
            Event::dispatch($event);
        } catch (Throwable $e) {
            SafeLog::warning('redline: event listener failed ('.$event::TYPE.'): '.$e::class.': '.Str::limit($e->getMessage(), 300));
        }
    }

    /**
     * Redline's own durable record of a write; never fails the write.
     */
    private static function store(RedlineEvent $event): void
    {
        try {
            $record = StoredEvent::create([
                'type' => $event::TYPE,
                'report_id' => $event->storedReportId(),
                'subject_type' => $event->anchor()->getMorphClass(),
                'subject_id' => $event->anchor()->getKey(),
                'actor_id' => $event->actor?->id,
                'context' => $event->context(),
                'report_snapshot' => $event->snapshot(),
            ]);

            // Read back what the column actually holds: the in-memory timestamp
            // carries microseconds the stored one does not.
            $record->refresh();

            $event->record = $record;
            $event->created_at = $record->created_at ?? $event->created_at;

            self::prune();
        } catch (Throwable $e) {
            SafeLog::warning('redline: event storage failed ('.$event::TYPE.'): '.$e::class.': '.Str::limit($e->getMessage(), 300));
        }
    }

    private static function prune(): void
    {
        try {
            $days = (int) config('redline.events.retention_days', 90);

            if ($days <= 0 || ! Cache::add('redline:events:prune', true, now()->addDay())) {
                return;
            }

            StoredEvent::query()->where('created_at', '<', now()->subDays($days))->delete();
        } catch (Throwable $e) {
            SafeLog::warning('redline: event prune failed: '.$e::class.': '.Str::limit($e->getMessage(), 300));
        }
    }
}
