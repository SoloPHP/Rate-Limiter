<?php

declare(strict_types=1);

namespace Solo\RateLimiter\Internal;

use Solo\RateLimiter\Exception\RateLimiterException;

/** @internal */
final class ProcessId
{
    /** Check before charging a hit. Cache availability, never the PID itself. */
    public static function ensureAvailable(): void
    {
        static $checked = false;
        if (!$checked) {
            self::current();
            $checked = true;
        }
    }

    public static function current(): int
    {
        $pid = function_exists('getmypid') ? getmypid() : false;
        if ($pid !== false) {
            return $pid;
        }
        if (function_exists('posix_getpid')) {
            return posix_getpid();
        }

        throw new RateLimiterException('Rate limiting requires a process ID from getmypid() or posix_getpid()');
    }
}
