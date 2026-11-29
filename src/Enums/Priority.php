<?php

namespace Zipavlin\Redline\Enums;

/**
 * Declaration order is the ascending severity order used by `sort[priority]`.
 * Deliberately no transition graph: any value is settable at any time.
 */
enum Priority: string
{
    case LOW = 'low';
    case NORMAL = 'normal';
    case HIGH = 'high';
    case CRITICAL = 'critical';

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
