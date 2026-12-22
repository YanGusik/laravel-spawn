<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;
use PDO;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;

use function Async\await;
use function Async\delay;
use function Async\spawn;

/**
 * A request that rewrites the settings of a connection and purges it, the usual switch to a tenant's
 * database, works on that database, and every other request stays on its own.
 */
class TenantConnectionTest extends AsyncTestCase
{
    private string $directory;

    private AsyncApplication $app;

    private DatabaseManager $db;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('PDO::ATTR_POOL_ENABLED')) {
            $this->markTestSkipped('needs the PDO pool');
        }

        $this->directory = sys_get_temp_dir().'/spawn-tenants-'.getmypid();
        mkdir($this->directory);

        foreach (['central', 'a', 'b'] as $name) {
            $pdo = new PDO('sqlite:'.$this->file($name));
            $pdo->exec('create table who (name text)');
            $pdo->exec("insert into who values ('$name')");
        }

        $this->app = $this->appWithConfig([
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => true, 'min' => 1, 'max' => 4, 'healthcheck_interval' => 0]],
            'database' => ['default' => 'tenant', 'connections' => [
                'tenant' => ['driver' => 'sqlite', 'database' => $this->file('central'), 'busy_timeout' => 1000],
            ]],
        ]);
        $this->app->instance('files', new \Illuminate\Filesystem\Filesystem());
        $this->app->register(\Illuminate\Events\EventServiceProvider::class);
        $this->app->register(\Illuminate\Database\DatabaseServiceProvider::class);
        $this->app->register(\Spawn\Laravel\AsyncServiceProvider::class);
        $this->app->boot();

        // The steps of WorkerBootstrap::run() that need no more services than this application has.
        $app = $this->app;
        (static fn () => self::configureDatabasePool($app))->bindTo(null, WorkerBootstrap::class)();
        $app->make('config')->bootCompleted();
        $app->enableAsyncMode();

        $this->db = $app->make('db');
    }

    protected function tearDown(): void
    {
        unset($this->app, $this->db);
        Container::setInstance(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        (function () {
            static::$resolvers = [];
        })->bindTo(null, Connection::class)();

        if (isset($this->directory)) {
            array_map(unlink(...), glob($this->directory.'/*'));
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    private function file(string $tenant): string
    {
        return $this->directory.'/'.$tenant.'.sqlite';
    }

    private function useTenant(string $tenant): void
    {
        $this->app->make('config')->set('database.connections.tenant.database', $this->file($tenant));
        $this->db->purge('tenant');
    }

    private function who(): string
    {
        return $this->db->connection('tenant')->table('who')->value('name');
    }

    /** How many files of the databases this process has open. */
    private function openFiles(string $tenant): int
    {
        $open = 0;

        foreach (scandir('/proc/self/fd') as $fd) {
            $open += (int) (@readlink('/proc/self/fd/'.$fd) === $this->file($tenant));
        }

        return $open;
    }

    public function test_two_requests_switching_at_once_read_their_own_database(): void
    {
        $tenant = fn (string $name) => function () use ($name) {
            $this->useTenant($name);
            $before = $this->who();
            delay(20);

            return [$before, $this->who()];
        };

        $this->assertSame(
            ['a' => ['a', 'a'], 'b' => ['b', 'b']],
            $this->runParallel(['a' => $tenant('a'), 'b' => $tenant('b')]),
        );
    }

    public function test_a_request_that_switches_leaves_the_others_on_the_configured_database(): void
    {
        $results = $this->runParallel([
            'central' => function () {
                $connection = $this->db->connection('tenant');
                $connection->beginTransaction();
                $connection->table('who')->insert(['name' => 'added']);
                delay(30);
                $level = $connection->transactionLevel();
                $connection->commit();

                return [$this->who(), $level, $this->db->connection('tenant') === $connection];
            },
            'a' => function () {
                delay(10);
                $this->useTenant('a');

                return $this->who();
            },
            'later' => function () {
                delay(60);

                return $this->who();
            },
        ]);

        $this->assertSame(['central' => ['central', 1, true], 'a' => 'a', 'later' => 'central'], $results);
    }

    public function test_the_switch_reaches_the_coroutines_of_its_request(): void
    {
        $names = $this->inRequest(function () {
            \Spawn\Laravel\Foundation\RequestContext::begin();
            $this->useTenant('a');

            return [$this->who(), await(spawn(fn () => $this->who()))];
        });

        $this->assertSame(['a', 'a'], $names);
    }

    /** As in Laravel: the settings of a connection are read when it is made, not at each query. */
    public function test_new_settings_wait_for_the_purge(): void
    {
        $names = $this->inRequest(function () {
            $names = [$this->who()];
            $this->app->make('config')->set('database.connections.tenant.database', $this->file('a'));
            $names[] = $this->who();
            $this->db->purge('tenant');
            $names[] = $this->who();

            return $names;
        });

        $this->assertSame(['central', 'central', 'a'], $names);
    }

    public function test_purge_then_settings_then_reconnect(): void
    {
        $names = $this->inRequest(function () {
            $this->db->purge('tenant');
            $this->app->make('config')->set('database.connections.tenant.database', $this->file('a'));

            $names = [$this->db->reconnect('tenant')->table('who')->value('name'), $this->who()];

            $this->app->make('config')->set('database.connections.tenant.database', $this->file('b'));

            return [...$names, $this->db->reconnect('tenant')->table('who')->value('name'), $this->who()];
        });

        $this->assertSame(['a', 'a', 'b', 'b'], $names);
        $this->assertSame('central', $this->inRequest(fn () => $this->who()));
    }

    public function test_a_connection_only_this_request_configured(): void
    {
        $name = $this->inRequest(function () {
            $config = $this->app->make('config');
            $config->set('database.connections.extra', ['database' => $this->file('b')] + $config->get('database.connections.tenant'));

            return $this->db->connection('extra')->table('who')->value('name');
        });

        $this->assertSame('b', $name);

        $this->expectException(InvalidArgumentException::class);
        $this->inRequest(fn () => $this->db->connection('extra'));
    }

    /** A connection object outliving a purge reconnects itself, and with the settings it was made with. */
    public function test_a_lost_connection_comes_back_to_its_own_database(): void
    {
        $results = $this->runParallel([
            'a' => function () {
                $shared = $this->db->connection('tenant');
                $this->useTenant('a');
                $mine = $this->db->connection('tenant');
                $mine->reconnect();
                $shared->reconnect();

                return [$mine->table('who')->value('name'), $shared->table('who')->value('name')];
            },
        ]);

        $this->assertSame(['a', 'central'], $results['a']);
        $this->assertSame('central', $this->inRequest(fn () => $this->who()));
    }

    public function test_a_purge_rolls_back_the_transaction_of_its_request(): void
    {
        $names = $this->inRequest(function () {
            $this->db->connection('tenant')->beginTransaction();
            $this->db->connection('tenant')->table('who')->insert(['name' => 'lost']);
            $this->db->purge('tenant');

            return [$this->db->connection('tenant')->transactionLevel(), $this->db->connection('tenant')->table('who')->count()];
        });

        $this->assertSame([0, 1], $names);
    }

    public function test_a_requests_connections_close_with_it(): void
    {
        if (! is_dir('/proc/self/fd')) {
            $this->markTestSkipped('needs /proc');
        }

        $during = $this->inRequest(function () {
            $this->useTenant('a');
            $this->who();

            return $this->openFiles('a');
        });

        // A connection refers to itself, and one left to the garbage collector stays open until it runs.
        gc_disable();

        try {
            for ($i = 0; $i < 5; $i++) {
                $this->inRequest(function () {
                    $this->useTenant('a');
                    $this->who();
                });
            }

            $after = $this->openFiles('a');
        } finally {
            gc_enable();
        }

        $this->assertSame([1, 0], [$during, $after]);
    }

    /** The pool runs the session statements on each link it opens, and start-up took them from the configured settings. */
    public function test_every_link_of_the_request_runs_with_its_settings(): void
    {
        $timeouts = $this->inRequest(function () {
            \Spawn\Laravel\Foundation\RequestContext::begin();
            $this->app->make('config')->set('database.connections.tenant.busy_timeout', 1234);
            $this->db->purge('tenant');

            $timeout = fn () => (int) current((array) $this->db->connection('tenant')->selectOne('pragma busy_timeout'));

            return $this->db->connection('tenant')->transaction(fn () => [$timeout(), await(spawn($timeout))]);
        });

        $this->assertSame([1234, 1234], $timeouts);
    }

    public function test_the_connections_of_a_request_are_listed_in_it(): void
    {
        $listed = $this->inRequest(function () {
            $this->useTenant('a');
            $mine = $this->db->connection('tenant');

            return $this->db->getConnections()['tenant'] === $mine;
        });

        $this->assertTrue($listed);
    }

    public function test_the_application_keeps_a_manager_of_its_own(): void
    {
        $app = $this->appWithConfig(['async' => [], 'database' => []]);
        $app->instance('files', new \Illuminate\Filesystem\Filesystem());
        $app->register(\Illuminate\Events\EventServiceProvider::class);
        $app->register(\Illuminate\Database\DatabaseServiceProvider::class);
        $own = new class($app, $app->make('db.factory')) extends DatabaseManager {};
        $app->singleton('db', fn () => $own);
        $app->register(\Spawn\Laravel\AsyncServiceProvider::class);

        $this->assertSame($own, $app->make('db'));
    }
}
