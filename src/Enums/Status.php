<?php

namespace Zipavlin\Redline\Enums;

enum Status: string
{
    case NEW = 'new';
    case NOTICED = 'noticed';
    case PROGRESS = 'progress';
    case RESOLVED = 'resolved';
    case DONE = 'done';

    /**
     * Open: work is still needed.
     *
     * @return self[]
     */
    public static function open(): array
    {
        return [self::NEW, self::NOTICED, self::PROGRESS];
    }

    /**
     * Closed: no work left.
     *
     * @return self[]
     */
    public static function closed(): array
    {
        return [self::RESOLVED, self::DONE];
    }

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * @return string[]
     */
    public static function openValues(): array
    {
        return array_map(fn (self $s) => $s->value, self::open());
    }

    /**
     * @return string[]
     */
    public static function closedValues(): array
    {
        return array_map(fn (self $s) => $s->value, self::closed());
    }

    /**
     * The chain is bidirectional and only adjacent steps are allowed, except
     * that `progress` may be skipped (noticed <-> resolved):
     *
     *   new <-> noticed <-> progress <-> resolved <-> done
     *                  \___ noticed <-> resolved ___/
     */
    public function canTransitionTo(self $to): bool
    {
        $edges = [
            [self::NEW, self::NOTICED],
            [self::NOTICED, self::PROGRESS],
            [self::PROGRESS, self::RESOLVED],
            [self::RESOLVED, self::DONE],
            [self::NOTICED, self::RESOLVED], // skip progress
        ];

        foreach ($edges as [$a, $b]) {
            if (($this === $a && $to === $b) || ($this === $b && $to === $a)) {
                return true;
            }
        }

        return false;
    }
}
