<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Cache\RateLimiter;
use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\RateLimiter as Limiter;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;
use Spawn\Laravel\Tests\Fixtures\RoundTripStore;

use function Async\delay;

/**
 * `RateLimiter::attempt()` with a limit of N runs N callbacks, however many callers arrive at
 * once. It is what hand-written login and one-time-code limits are made of.
 *
 * The store suspends on every call, as Redis, Memcached and a database store do.
 */
class AtomicRateLimiterTest extends AsyncTestCase
{
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    private function worker(array $async = []): AsyncApplication
    {
        $app = new AsyncApplication(sys_get_temp_dir());

        $app->instance('files', new Filesystem());
        $app->instance('config', new Repository([
            'async' => $async + ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
            'cache' => ['default' => 'remote', 'stores' => ['remote' => ['driver' => 'remote']]],
        ]));

        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        foreach ([EventServiceProvider::class, CacheServiceProvider::class, AsyncServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        Cache::extend('remote', fn () => Cache::repository(new RoundTripStore()));

        $app->boot();
        WorkerBootstrap::run($app);

        return $app;
    }

    public function test_concurrent_attempts_run_as_many_callbacks_as_the_limit_allows(): void
    {
        $this->worker();
        $ran = 0;

        $answers = $this->runParallel(array_fill(0, 6, function () use (&$ran) {
            return Limiter::attempt('login', 3, function () use (&$ran): string {
                $ran++;
                delay(20);

                return 'let in';
            });
        }));

        $this->assertSame(3, $ran);
        $this->assertSame(['let in' => 3, '' => 3], array_count_values(array_map(strval(...), $answers)));
    }

    public function test_sequential_attempts_are_charged_as_laravel_charges_them(): void
    {
        $this->worker();

        $this->inRequest(function (): void {
            $this->assertTrue(Limiter::attempt('send', 2, static fn () => null));

            try {
                Limiter::attempt('send', 2, static fn () => throw new \DomainException('not sent'));
                $this->fail('the exception of the callback was swallowed');
            } catch (\DomainException) {
            }

            $this->assertSame(1, (int) Limiter::attempts('send'), 'an attempt that failed was charged');
            $this->assertFalse(Limiter::attempt('send', 2, static fn () => false));
            $this->assertSame(2, (int) Limiter::attempts('send'));
            $this->assertFalse(Limiter::attempt('send', 2, fn () => $this->fail('over the limit')));
            $this->assertSame(2, (int) Limiter::attempts('send'), 'a refused attempt was charged');
        });
    }

    public function test_a_callback_that_clears_the_limiter_and_throws_leaves_it_clear(): void
    {
        $this->worker();

        $this->inRequest(function (): void {
            try {
                Limiter::attempt('login', 3, static function (): never {
                    Limiter::clear('login');

                    throw new \DomainException();
                });
            } catch (\DomainException) {
            }

            $this->assertSame(0, (int) Limiter::attempts('login'));
        });
    }

    public function test_it_is_laravels_own_with_atomic_throttling_off(): void
    {
        $app = $this->worker(['atomic_throttle' => false]);

        $this->assertSame(RateLimiter::class, $app->make(RateLimiter::class)::class);
    }
}
