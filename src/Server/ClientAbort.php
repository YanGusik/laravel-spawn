<?php

namespace Spawn\Laravel\Server;

use Throwable;

/**
 * Whether a Throwable is the server's cancellation of a handler whose client went away.
 *
 * true_async_server 1.1 cancels an HTTP/1 handler with TrueAsync\HttpException code 499
 * when the peer closes or resets the connection. That is an ordinary end of a request,
 * not an application error: the server logs nothing for it, and Laravel must not either.
 *
 * @internal
 */
final class ClientAbort
{
    public static function is(Throwable $e): bool
    {
        return $e instanceof \TrueAsync\HttpException && $e->getCode() === 499;
    }
}
