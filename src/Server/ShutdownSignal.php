<?php

namespace Spawn\Laravel\Server;

use Async\Signal;

/**
 * The signals that ask a server to stop gracefully.
 *
 * SIGQUIT is one of them: the TrueAsync images, as the official PHP ones, declare it their
 * STOPSIGNAL, php-fpm's graceful stop, so it is what `docker stop` sends. As PID 1 a process
 * without a handler for it never sees it, and is killed once the grace period is over.
 *
 * @internal
 */
final class ShutdownSignal
{
    /**
     * Suspend the coroutine until one of them arrives.
     */
    public static function await(): void
    {
        $signals = [Signal::SIGINT, Signal::SIGTERM];

        if (PHP_OS_FAMILY !== 'Windows') {
            $signals[] = Signal::SIGQUIT;
        }

        \Async\await_any_or_fail(array_map(\Async\signal(...), $signals));
    }
}
