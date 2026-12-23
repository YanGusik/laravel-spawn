<?php

/**
 * Serves requests through Laravel's own middleware and prints what each leaves in the worker's memory.
 *
 * Runs in a process of its own with opcache on: some of what PHP keeps per closure it keeps only for cached code.
 * Driven by {@see \Spawn\Laravel\Tests\RequestMemoryE2ETest}.
 */

use Async\Scope;
use Illuminate\Http\Request;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\RequestContext;
use Spawn\Laravel\Tests\BootsHttpApplication;

require __DIR__.'/../../vendor/autoload.php';

class StockMiddlewareKernel extends Illuminate\Foundation\Http\Kernel
{
    /** The global middleware of a new Laravel application, and the session of its web group. */
    protected $middleware = [
        Illuminate\Http\Middleware\TrustProxies::class,
        Illuminate\Http\Middleware\HandleCors::class,
        Illuminate\Http\Middleware\ValidatePostSize::class,
        Illuminate\Foundation\Http\Middleware\TrimStrings::class,
        Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        Illuminate\Session\Middleware\StartSession::class,
    ];
}

$worker = new class {
    use BootsHttpApplication;

    public readonly AsyncApplication $app;

    public function start(): void
    {
        $this->app = $this->httpApp(StockMiddlewareKernel::class, [
            'app' => ['debug' => false],
            'session' => ['driver' => 'array'],
            'cors' => ['paths' => ['*'], 'allowed_origins' => ['*']],
        ]);
        $this->app->make('router')->get('/ping', static fn (): string => 'pong');
        $this->app->make('config')->bootCompleted();
        $this->app->make('events')->bootCompleted();
        $this->app->make('router')->bootCompleted();
        $this->app->enableAsyncMode();
    }

    /** One request in a scope of its own, as a server runs it. */
    public function request(): void
    {
        $scope = new Scope();
        $scope->spawn(function (): void {
            RequestContext::begin();

            if ($this->get($this->app, '/ping?a=1') !== 'pong') {
                throw new RuntimeException('the route did not answer');
            }
        });
        $scope->awaitCompletion(Async\timeout(5000));
    }

    public function serveMany(int $requests): int
    {
        for ($i = 0; $i < $requests; $i++) {
            $this->request();
        }

        // The scheduler frees the finished coroutines once this one lets it run.
        Async\delay(1);
        gc_collect_cycles();
        Async\delay(1);

        return memory_get_usage();
    }
};

$worker->start();
$worker->serveMany(1000);

$before = $worker->serveMany(1000);
$after = $worker->serveMany(3000);

printf(
    "opcache %s, %.1f bytes a request\n",
    (opcache_get_status(false)['opcache_enabled'] ?? false) ? 'on' : 'off',
    ($after - $before) / 3000,
);
