<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;

use function Async\current_context;
use function Async\delay;

function issue110_once_token(): mixed
{
    return once(fn () => current_context()->find('test.token'));
}

class OnceAndArrayCacheIsolationTest extends AsyncTestCase
{
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    private function appWithCache(): AsyncApplication
    {
        $app = new AsyncApplication(sys_get_temp_dir());

        $app->instance('files', new Filesystem());
        $app->instance('env', 'testing');
        $app->instance('config', new Repository([
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
            'cache' => [
                'default' => 'array',
                'stores' => ['array' => ['driver' => 'array']],
            ],
        ]));

        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        $app->register(EventServiceProvider::class);
        $app->register(CacheServiceProvider::class);
        $app->register(AsyncServiceProvider::class);
        $app->boot();

        WorkerBootstrap::run($app);

        return $app;
    }

    public function test_once_values_belong_to_the_request(): void
    {
        $this->createApp();

        $results = $this->runParallel([
            'a' => function () {
                current_context()->set('test.token', 'tok-a');
                $first = issue110_once_token();
                delay(30);
                $second = issue110_once_token();

                return [$first, $second];
            },
            'b' => function () {
                delay(10);
                current_context()->set('test.token', 'tok-b');
                $first = issue110_once_token();
                delay(20);
                $second = issue110_once_token();

                return [$first, $second];
            },
        ]);

        $this->assertSame(['tok-a', 'tok-a'], $results['a']);
        $this->assertSame(['tok-b', 'tok-b'], $results['b']);

        $later = $this->inRequest(function () {
            current_context()->set('test.token', 'tok-later');

            return [issue110_once_token(), issue110_once_token()];
        });

        $this->assertSame(['tok-later', 'tok-later'], $later, 'a later request read the previous request\'s value');
    }

    public function test_once_on_a_shared_service_belongs_to_the_request(): void
    {
        $this->createApp();

        $service = new class {
            public function token(): mixed
            {
                return once(fn () => current_context()->find('test.token'));
            }
        };

        $results = $this->runParallel([
            'a' => function () use ($service) {
                current_context()->set('test.token', 'a');
                $first = $service->token();
                delay(30);

                return [$first, $service->token()];
            },
            'b' => function () use ($service) {
                delay(10);
                current_context()->set('test.token', 'b');
                $first = $service->token();
                delay(20);

                return [$first, $service->token()];
            },
        ]);

        $this->assertSame(['a', 'a'], $results['a']);
        $this->assertSame(['b', 'b'], $results['b']);
    }

    public function test_array_cache_store_is_isolated_per_request(): void
    {
        $app = $this->appWithCache();

        $results = $this->runParallel([
            'a' => function () use ($app) {
                $store = $app->make('cache')->store('array');
                $store->put('k', 'a', 60);
                delay(30);

                return $store->get('k');
            },
            'b' => function () use ($app) {
                delay(10);
                $store = $app->make('cache')->store('array');
                $store->put('k', 'b', 60);
                delay(5);

                return $store->get('k');
            },
        ]);

        $this->assertSame('a', $results['a']);
        $this->assertSame('b', $results['b']);

        $later = $this->inRequest(fn () => $app->make('cache')->store('array')->get('k'));
        $this->assertNull($later, 'a later request read a value left by an earlier one');
    }

    /**
     * A dot in a cache key is a character of it, not a path into another entry.
     */
    public function test_touch_takes_the_key_as_it_is(): void
    {
        $app = $this->appWithCache();

        [$missing, $unchanged, $dotted, $numeric] = $this->inRequest(function () use ($app) {
            $store = $app->make('cache')->store('array')->getStore();
            $store->put('user', ['name' => 'Ann'], 60);
            $store->put('user.7', 'Bob', 60);
            $store->put('7', 'Eve', 60);
            $before = $store->all();

            return [
                $store->touch('user.value', 120),
                $store->all() === $before,
                [$store->touch('user.7', 120), $store->get('user.7')],
                [$store->touch('7', 120), $store->get('7')],
            ];
        });

        $this->assertFalse($missing);
        $this->assertTrue($unchanged, 'touch() of a missing key changed the store');
        $this->assertSame([true, 'Bob'], $dotted);
        $this->assertSame([true, 'Eve'], $numeric);
    }

    public function test_array_cache_store_operations_and_locks_are_isolated(): void
    {
        $app = $this->appWithCache();

        $operations = $this->inRequest(function () use ($app) {
            $store = $app->make('cache')->store('array');
            $store->put('n', 1, 60);
            $store->put('m', 2, 60);
            $touched = $store->touch('n', 120);
            $store->increment('n', 4);
            $values = $store->all();
            $flushed = $store->flush();

            return [
                'touched' => $touched,
                'n' => $values['n']['value'] ?? null,
                'm' => $values['m']['value'] ?? null,
                'flushed' => $flushed,
                'after' => $store->all(),
            ];
        });

        $this->assertTrue($operations['touched']);
        $this->assertSame(5, $operations['n']);
        $this->assertSame(2, $operations['m']);
        $this->assertTrue($operations['flushed']);
        $this->assertSame([], $operations['after']);

        $locks = $this->runParallel([
            'a' => function () use ($app) {
                $store = $app->make('cache')->store('array');
                $lock = $store->lock('job', 60);
                $acquired = $lock->get();
                delay(30);
                $lock->release();

                return $acquired;
            },
            'b' => function () use ($app) {
                delay(10);
                $store = $app->make('cache')->store('array');
                $lock = $store->lock('job', 60);
                $acquired = $lock->get();
                if ($acquired) {
                    $lock->release();
                }

                return $acquired;
            },
        ]);

        $this->assertTrue($locks['a']);
        $this->assertTrue($locks['b'], 'one request\'s array lock blocked another request');
    }
}
