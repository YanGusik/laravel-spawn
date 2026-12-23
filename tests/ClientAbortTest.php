<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\View\ViewException;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Server\ClientAbort;

if (! class_exists(\TrueAsync\HttpException::class)) {
    eval('namespace TrueAsync; class HttpException extends \RuntimeException {}');
}

if (! class_exists(\NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler::class)) {
    // As nunomaduro/collision declares it: the application's handler is in a protected property.
    eval('namespace NunoMaduro\Collision\Adapters\Laravel; final class ExceptionHandler
        implements \Illuminate\Contracts\Debug\ExceptionHandler
        {
            protected $appExceptionHandler;
            protected $container;

            public function __construct($container, $appExceptionHandler)
            {
                $this->container = $container;
                $this->appExceptionHandler = $appExceptionHandler;
            }

            public function report(\Throwable $e) { $this->appExceptionHandler->report($e); }
            public function shouldReport(\Throwable $e) { return $this->appExceptionHandler->shouldReport($e); }
            public function render($request, \Throwable $e) { return $this->appExceptionHandler->render($request, $e); }
            public function renderForConsole($output, \Throwable $e) {}
        }');
}

class ClientAbortTest extends AsyncTestCase
{
    public function test_only_the_499_http_exception_is_a_client_abort(): void
    {
        $this->assertTrue(ClientAbort::is(new \TrueAsync\HttpException('connection closed by peer', 499)));
        $this->assertFalse(ClientAbort::is(new \TrueAsync\HttpException('not found', 404)));
        $this->assertFalse(ClientAbort::is(new \RuntimeException('connection closed by peer', 499)));
    }

    /**
     * The view engine rethrows whatever a template threw as a ViewException, one per included view.
     */
    public function test_an_abort_inside_a_template_is_a_client_abort(): void
    {
        $view = $this->inView($this->inView($this->abort()));

        $this->assertTrue(ClientAbort::is($view));
        $this->assertFalse(ClientAbort::is($this->inView(new \RuntimeException('undefined variable'))));
    }

    /**
     * phpredis throws its own read error over the cancellation that interrupted the read.
     */
    public function test_an_abort_while_a_redis_reply_is_awaited_is_a_client_abort(): void
    {
        foreach (['read error on connection to redis:6379', 'read error on connection', 'socket error on read socket'] as $message) {
            $this->assertTrue(ClientAbort::is(new \RedisException($message, 0, $this->abort())), $message);
            $this->assertFalse(ClientAbort::is(new \RedisException($message)), $message);
        }

        $this->assertTrue(ClientAbort::is(
            $this->inView(new \RedisException('read error on connection to redis:6379', 0, $this->abort()))
        ));
    }

    /**
     * PHP hangs the 499 behind whatever a `finally` or a destructor throws while the request unwinds.
     */
    public function test_a_failure_of_the_cleanup_after_an_abort_is_not_a_client_abort(): void
    {
        $failure = null;

        try {
            try {
                throw $this->abort();
            } finally {
                throw new \RuntimeException('the lock could not be released');
            }
        } catch (\RuntimeException $failure) {
        }

        $this->assertSame(499, $failure->getPrevious()?->getCode());
        $this->assertFalse(ClientAbort::is($failure));
        $this->assertFalse(ClientAbort::is($this->inView($failure)));

        foreach (['Connection refused', 'Connection lost', 'READONLY You can\'t write against a read only replica.'] as $message) {
            $this->assertFalse(ClientAbort::is(new \RedisException($message, 0, $this->abort())), $message);
        }
    }

    /**
     * Collision registers before this package, builds the application's handler and wraps it in its own.
     */
    public function test_a_handler_wrapped_by_collision_does_not_report_client_aborts(): void
    {
        $app = new AsyncApplication(sys_get_temp_dir());
        $app->instance('config', new Repository([
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
        ]));

        $app->singleton(ExceptionHandler::class, fn () => new Handler($app));
        $inner = $app->make(ExceptionHandler::class);
        $app->singleton(
            ExceptionHandler::class,
            fn () => new \NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler($app, $inner),
        );
        $app->register(AsyncServiceProvider::class);
        $handler = $app->make(ExceptionHandler::class);

        $this->assertInstanceOf(\NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler::class, $handler);
        $this->assertFalse($handler->shouldReport($this->abort()));
        $this->assertTrue($handler->shouldReport(new \RuntimeException('ordinary failure')));
    }

    private function abort(): \TrueAsync\HttpException
    {
        return new \TrueAsync\HttpException('connection closed by peer', 499);
    }

    private function inView(\Throwable $e): ViewException
    {
        return new ViewException($e->getMessage().' (View: /app/page.blade.php)', 0, 1, $e->getFile(), $e->getLine(), $e);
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
