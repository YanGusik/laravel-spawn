<?php

namespace Bench\Http;

use Closure;
use Illuminate\Http\Request;

/**
 * Terminable middleware whose terminate() takes 600 ms, as a Sentry flush or an afterResponse
 * job can: the client must not wait for it (ResponseFramingE2ETest).
 */
class SlowTerminate
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }

    public function terminate(Request $request, $response): void
    {
        \Async\delay(600);
    }
}
