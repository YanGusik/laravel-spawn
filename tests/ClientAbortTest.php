<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Server\ClientAbort;

if (! class_exists(\TrueAsync\HttpException::class)) {
    eval('namespace TrueAsync; class HttpException extends \RuntimeException {}');
}

class ClientAbortTest extends AsyncTestCase
{
    public function test_only_the_499_http_exception_is_a_client_abort(): void
    {
        $this->assertTrue(ClientAbort::is(new \TrueAsync\HttpException('connection closed by peer', 499)));
        $this->assertFalse(ClientAbort::is(new \TrueAsync\HttpException('not found', 404)));
        $this->assertFalse(ClientAbort::is(new \RuntimeException('connection closed by peer', 499)));
    }

    public function test_the_application_exception_handler_does_not_report_client_aborts(): void
    {
        $app = new AsyncApplication(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
        ]));

        $app->register(AsyncServiceProvider::class);
        $app->singleton(ExceptionHandler::class, fn () => new Handler($app));
        $handler = $app->make(ExceptionHandler::class);

        $this->assertFalse($handler->shouldReport(new \TrueAsync\HttpException('connection closed by peer', 499)));
        $this->assertTrue($handler->shouldReport(new \TrueAsync\HttpException('not found', 404)));
        $this->assertTrue($handler->shouldReport(new \RuntimeException('ordinary failure')));
    }
}
