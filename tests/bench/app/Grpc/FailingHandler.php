<?php

namespace Bench\Grpc;

use TrueAsync\HttpRequest;
use TrueAsync\HttpResponse;

/**
 * Fails with a message a client must not see and, in debug mode, with one a trailer cannot carry as it is.
 */
class FailingHandler
{
    public function fail(HttpRequest $req, HttpResponse $res): void
    {
        throw new \RuntimeException('SQLSTATE password=hunter2');
    }

    public function failInDebug(HttpRequest $req, HttpResponse $res): void
    {
        config()->set('app.debug', true);

        throw new \RuntimeException("100% wrong\nsecond line é");
    }
}
