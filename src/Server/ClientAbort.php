<?php

namespace Spawn\Laravel\Server;

use Illuminate\View\ViewException;
use Throwable;

/**
 * Whether a Throwable is the server's cancellation of a handler whose client went away.
 *
 * true_async_server 1.1 cancels an HTTP/1 handler with TrueAsync\HttpException code 499
 * when the peer closes or resets the connection. That is an ordinary end of a request,
 * not an application error: the server logs nothing for it, and Laravel must not either.
 *
 * The cancellation can arrive inside another exception, and only two known wrappers are opened
 * for it. A walk down every getPrevious() would hide real failures: PHP hangs the 499 behind
 * whatever a `finally` or a destructor throws while the cancelled request unwinds.
 *
 * @internal
 */
final class ClientAbort
{
    /**
     * What phpredis throws over an exception that interrupted the wait for a reply. Its other
     * errors, such as a refused connection, are failures of their own even with a 499 behind them.
     */
    private const REDIS_READ_ERRORS = ['read error on connection', 'socket error on read socket'];

    public static function is(Throwable $e): bool
    {
        while (self::wraps($e) && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e instanceof \TrueAsync\HttpException && $e->getCode() === 499;
    }

    private static function wraps(Throwable $e): bool
    {
        if ($e instanceof ViewException) {
            return true;
        }

        if (! $e instanceof \RedisException) {
            return false;
        }

        foreach (self::REDIS_READ_ERRORS as $message) {
            if (str_starts_with($e->getMessage(), $message)) {
                return true;
            }
        }

        return false;
    }
}
