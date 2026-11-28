<?php

namespace Zipavlin\Redline\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A warning that never reaches the caller: a throwing log channel must not
 * turn a best-effort diagnostics write into a 500.
 */
class SafeLog
{
    public static function warning(string $message): void
    {
        try {
            Log::warning($message);
        } catch (Throwable) {
            //
        }
    }
}
