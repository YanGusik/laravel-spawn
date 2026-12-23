<?php

namespace Spawn\Laravel\Tests;

use Closure;
use Illuminate\Auth\Passwords\PasswordBrokerManager;
use Illuminate\Bus\BatchRepository;
use Illuminate\Bus\DatabaseBatchRepository;
use Illuminate\Bus\PendingBatch;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Database\Connection;
use Illuminate\Queue\Connectors\DatabaseConnector;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\ServiceProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

use function Async\delay;

/**
 * The services of Laravel that keep a database connection and live as long as the worker work on the connection of
 * the request that uses them: the cache store and its locks, the queue, job batches and password reset tokens.
 */
class SharedDatabaseServicesTest extends AsyncTestCase
{
    use BootsTenantWorker {
        setUp as private createDatabases;
        startWorker as private startTenantWorker;
    }

    protected function setUp(): void
    {
        $this->createDatabases();

        foreach (self::DATABASES as $name) {
            (new PDO('sqlite:'.$this->file($name)))->exec('
                create table cache ("key" text primary key, value text, expiration int);
                create table cache_locks ("key" text primary key, owner text, expiration int);
                create table jobs (id integer primary key, queue text, payload text, attempts int, reserved_at int, available_at int, created_at int);
                create table job_batches (id text primary key, name text, total_jobs int, pending_jobs int, failed_jobs int, failed_job_ids text, options text, cancelled_at int, created_at int, finished_at int);
                create table tokens (email text primary key, token text, created_at text);
            ');
        }
    }

    /**
     * @param  list<class-string>  $late
     * @param  Closure|null  $atBoot
     * @param  array<string, mixed>  $config
     */
    private function startWorker(array $late = [], ?Closure $atBoot = null, array $config = [], bool $serve = true): void
    {
        $this->startTenantWorker(
            late: [
                \Illuminate\Cache\CacheServiceProvider::class,
                \Illuminate\Queue\QueueServiceProvider::class,
                \Illuminate\Bus\BusServiceProvider::class,
                \Illuminate\Hashing\HashServiceProvider::class,
                \Illuminate\Auth\Passwords\PasswordResetServiceProvider::class,
                ...$late,
            ],
            atBoot: $atBoot,
            config: array_replace_recursive([
                'cache' => ['default' => 'database', 'prefix' => 'p', 'stores' => [
                    'database' => ['driver' => 'database', 'table' => 'cache', 'connection' => null],
                ]],
                'queue' => [
                    'default' => 'database',
                    'connections' => ['database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default', 'connection' => null]],
                    'batching' => ['database' => null, 'table' => 'job_batches'],
                ],
                'hashing' => ['driver' => 'bcrypt', 'bcrypt' => ['rounds' => 4]],
                'auth' => [
                    'defaults' => ['passwords' => 'users'],
                    'passwords' => ['users' => ['provider' => 'users', 'table' => 'tokens']],
                    'providers' => ['users' => ['driver' => 'database', 'table' => 'users']],
                ],
            ], $config),
            serve: $serve,
        );
    }

    /** @return array<string, int> by database, how many rows its table has */
    private function rows(string $table): array
    {
        $rows = [];

        foreach (self::DATABASES as $name) {
            $rows[$name] = (int) (new PDO('sqlite:'.$this->file($name)))->query("select count(*) from $table")->fetchColumn();
        }

        return $rows;
    }

    private static function user(string $email): CanResetPassword
    {
        return new class($email) implements CanResetPassword {
            public function __construct(private string $email)
            {
            }

            public function getEmailForPasswordReset()
            {
                return $this->email;
            }

            public function sendPasswordResetNotification($token)
            {
            }
        };
    }

    /**
     * @return array<string, array{string, Closure(self, string): mixed}> the table a service writes one row to, and
     *   the write for a tenant
     */
    public static function services(): array
    {
        return [
            'cache' => ['cache', fn (self $test, string $tenant) => $test->app->make('cache')->put('k', "of $tenant", 600)],
            'cache lock' => ['cache_locks', fn (self $test) => $test->app->make('cache')->lock('l', 600)->get()],
            'queue' => ['jobs', fn (self $test, string $tenant) => $test->app->make('queue')->connection()->pushRaw("of $tenant")],
            'batches' => ['job_batches', fn (self $test) => $test->app->make(BatchRepository::class)
                ->store(new PendingBatch($test->app, collect()))],
            'password tokens' => ['tokens', fn (self $test, string $tenant) => Password::broker()->getRepository()
                ->create(self::user("$tenant@example.com"))],
        ];
    }

    /** @return iterable<string, array{string, Closure, list<string|null>}> */
    public static function orders(): iterable
    {
        foreach (self::services() as $service => $case) {
            yield "$service, a tenant first" => [...$case, ['a', 'b', null]];
            yield "$service, no tenant first" => [...$case, [null, 'a', 'b']];
        }
    }

    /** @param  list<string|null>  $order  the tenants of the requests, null for one without a tenant */
    #[DataProvider('orders')]
    public function test_requests_one_after_another_write_to_their_own_database(string $table, Closure $write, array $order): void
    {
        $this->startWorker();

        foreach ($order as $tenant) {
            $this->request(function () use ($tenant, $write) {
                if ($tenant !== null) {
                    $this->switchTo($tenant);
                }

                $write($this, $tenant ?? 'central');
            });
        }

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows($table));
    }

    #[DataProvider('services')]
    public function test_overlapping_requests_write_to_their_own_database(string $table, Closure $write): void
    {
        $this->startWorker();

        $request = fn (?string $tenant) => function () use ($tenant, $write) {
            if ($tenant !== null) {
                $this->switchTo($tenant);
            }

            delay(10);
            $write($this, $tenant ?? 'central');
        };

        $this->requests([$request('a'), $request(null), $request('b')]);

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows($table));
    }

    /** The switch that registers a connection of the tenant's and makes it the default one. */
    #[DataProvider('services')]
    public function test_a_default_connection_the_request_registered(string $table, Closure $write): void
    {
        $this->startWorker();

        foreach (['a', 'b', null] as $tenant) {
            $this->request(function () use ($tenant, $write) {
                if ($tenant !== null) {
                    $this->db->connectUsing('t', $this->settings($tenant), force: true);
                    $this->db->setDefaultConnection('t');
                }

                $write($this, $tenant ?? 'central');
            });
        }

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows($table));
    }

    public function test_a_tenant_reads_nothing_of_what_another_cached(): void
    {
        $this->startWorker();

        $visit = fn (string $tenant) => $this->request(function () use ($tenant) {
            $this->switchTo($tenant);
            $cache = $this->app->make('cache');
            $found = $cache->get('k');
            $cache->put('k', "secret of $tenant", 600);
            $lock = $cache->lock('l', 600)->get();

            return [$found, $cache->get('k'), $lock, $cache->increment('n'), $cache->add('n', 5, 600), $cache->increment('n')];
        });

        $this->assertSame([
            [null, 'secret of a', true, false, true, 6],
            [null, 'secret of b', true, false, true, 6],
            ['secret of a', 'secret of a', false, 7, false, 8],
        ], [$visit('a'), $visit('b'), $visit('a')]);
    }

    public function test_the_named_connections_of_the_cache_are_the_requests(): void
    {
        $this->startWorker(config: [
            'database' => ['default' => 'tenant', 'connections' => [
                'tenant' => $this->settings('central'),
                'locks' => $this->settings('central'),
            ]],
            'cache' => ['stores' => ['database' => ['connection' => 'tenant', 'lock_connection' => 'locks']]],
        ]);

        foreach (['a', 'b'] as $tenant) {
            $this->request(function () use ($tenant) {
                $this->switchTo($tenant);
                $this->app->make('config')->set('database.default', 'nobody');
                $this->app->make('cache')->put('k', 'v', 600);
                $this->app->make('cache')->lock("l of $tenant", 600)->get();
            });
        }

        $this->assertSame(['central' => 0, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows('cache'));
        $this->assertSame(['central' => 2, 'a' => 0, 'b' => 0, 'c' => 0], $this->rows('cache_locks'));
    }

    /** As in a process of php-fpm, which builds the store once: the default connection of then stays the store's. */
    public function test_a_later_default_connection_leaves_the_store_and_its_locks_where_they_are(): void
    {
        $this->startWorker();

        $this->request(function () {
            $this->app->make('cache')->get('k');
            $this->db->connectUsing('t', $this->settings('a'));
            $this->db->setDefaultConnection('t');
            $this->app->make('cache')->put('k', 'v', 600);
            $this->app->make('cache')->lock('l', 600)->get();
        });

        $this->assertSame([1, 1], [$this->rows('cache')['central'], $this->rows('cache_locks')['central']]);
    }

    /** stancl/tenancy gives the store the tenant's connection itself. */
    public function test_a_connection_a_request_puts_into_the_store_is_that_requests(): void
    {
        $this->startWorker();
        $this->request(fn () => $this->app->make('cache')->get('k'));

        $this->requests([
            'tenant' => function () {
                $store = $this->app->make('cache')->store()->getStore();
                $connection = $this->db->connectUsing('t', $this->settings('a'));
                $store->setConnection($connection)->setLockConnection($connection);
                delay(20);
                $store->put('k', 'v', 600);
                $store->lock('l', 600)->get();
                $this->assertSame($connection, $store->getConnection());
            },
            'beside it' => function () {
                delay(10);
                $this->app->make('cache')->put('k', 'v', 600);
                delay(20);
                $this->app->make('cache')->lock('l', 600)->get();
            },
        ]);

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows('cache'));
        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows('cache_locks'));
    }

    /**
     * @return array<string, array{string, Closure(self): mixed, Closure(self, string): mixed}> the table, what builds
     *   the service, and a write
     */
    public static function builtServices(): array
    {
        $build = [
            'cache' => fn (self $test) => $test->app->make('cache')->store(),
            'cache lock' => fn (self $test) => $test->app->make('cache')->store(),
            'queue' => fn (self $test) => $test->app->make('queue')->connection(),
            'batches' => fn (self $test) => $test->app->make(BatchRepository::class),
            'password tokens' => fn () => Password::broker(),
        ];

        $services = self::services();

        return array_map(
            static fn (string $service) => [$services[$service][0], $build[$service], $services[$service][1]],
            array_combine(array_keys($build), array_keys($build)),
        );
    }

    /** As in Laravel, whose service has the connection it was built with: a central queue:work finds every job. */
    #[DataProvider('builtServices')]
    public function test_a_service_built_at_boot_stays_on_the_default_connection_of_then(string $table, Closure $build, Closure $write): void
    {
        $this->startWorker(atBoot: fn () => $build($this));

        foreach (['a', 'b'] as $tenant) {
            $this->request(function () use ($tenant, $write) {
                $this->db->connectUsing('t', $this->settings($tenant), force: true);
                $this->db->setDefaultConnection('t');
                $write($this, $tenant);
            });
        }

        $rows = $this->rows($table);
        $this->assertSame([true, 0, 0], [$rows['central'] > 0, $rows['a'], $rows['b']]);
    }

    #[DataProvider('builtServices')]
    public function test_a_service_built_at_boot_follows_what_its_name_stands_for(string $table, Closure $build, Closure $write): void
    {
        $this->startWorker(atBoot: fn () => $build($this));

        foreach (['a', 'b', null] as $tenant) {
            $this->request(function () use ($tenant, $write) {
                if ($tenant !== null) {
                    $this->switchTo($tenant);
                }

                $write($this, $tenant ?? 'central');
            });
        }

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows($table));
    }

    /** @return iterable<string, array{string, Closure(self): mixed, string, Closure, Closure}> */
    public static function bootDefaults(): iterable
    {
        $defaults = [
            'the write side' => ['central', fn (self $test) => $test->db->setDefaultConnection('tenant::write')],
            'the read side' => ['central', fn (self $test) => $test->db->setDefaultConnection('tenant::read')],
            'one of connectUsing()' => ['c', function (self $test) {
                // Copied settings carry the name of the connection they come from.
                $test->db->connectUsing('reports', ['database' => $test->file('c')] + $test->db->connection('tenant')->getConfig());
                $test->db->setDefaultConnection('reports');
            }],
            'one of build()' => ['c', fn (self $test) => $test->db->setDefaultConnection($test->db->build($test->settings('c'))->getName())],
        ];

        foreach ($defaults as $name => [$database, $set]) {
            foreach (self::builtServices() as $service => [$table, $build, $write]) {
                yield "$service on $name" => [$database, $set, $table, $build, $write];
            }
        }
    }

    #[DataProvider('bootDefaults')]
    public function test_the_default_connection_of_boot_may_be_any(string $database, Closure $setDefault, string $table, Closure $build, Closure $write): void
    {
        $this->startWorker(atBoot: function () use ($setDefault, $build) {
            $setDefault($this);
            $build($this);
        });
        $this->request(function () use ($write) {
            $this->db->connectUsing('t', $this->settings('a'));
            $this->db->setDefaultConnection('t');
            $write($this, 'a');
        });

        $this->assertSame([$database => 1] + array_fill_keys(self::DATABASES, 0), [$database => $this->rows($table)[$database]] + $this->rows($table));
    }

    public function test_a_connection_a_provider_puts_into_the_store_is_everybodys(): void
    {
        $this->startWorker(atBoot: function () {
            $reports = $this->db->connectUsing('reports', ['database' => $this->file('c')] + $this->db->connection('tenant')->getConfig());
            $this->app->make('cache')->store()->getStore()->setConnection($reports)->setLockConnection($reports);
        });

        $request = fn (string $key) => function () use ($key) {
            $this->app->make('cache')->put($key, 'v', 600);
            $this->app->make('cache')->lock($key, 600)->get();
        };
        $this->requests([$request('k'), $request('l')]);

        $this->assertSame(['central' => 0, 'a' => 0, 'b' => 0, 'c' => 2], $this->rows('cache'));
        $this->assertSame(['central' => 0, 'a' => 0, 'b' => 0, 'c' => 2], $this->rows('cache_locks'));
    }

    /** One the manager does not know, which has no name to ask for. */
    public function test_a_connection_of_no_name_a_provider_puts_into_the_store_is_everybodys(): void
    {
        $this->startWorker(atBoot: fn () => $this->app->make('cache')->store()->getStore()
            ->setConnection($this->app->make('db.factory')->make($this->settings('c'))));

        $this->request(fn () => $this->app->make('cache')->put('k', 'v', 600));

        $this->assertSame(['central' => 0, 'a' => 0, 'b' => 0, 'c' => 1], $this->rows('cache'));
    }

    /** Repository::__clone() clones its store, so that the clone can be given a connection of its own. */
    public function test_a_clone_of_the_store_has_connections_of_its_own(): void
    {
        $this->startWorker(atBoot: fn () => $this->app->make('cache')->store());

        $this->request(function () {
            $original = $this->app->make('cache')->store();
            $original->getStore()->setLockConnection($this->db->connectUsing('b', $this->settings('b')));
            $clone = clone $original;
            $clone->getStore()->setConnection($this->db->connectUsing('a', $this->settings('a')));
            $clone->put('k', 'v', 600);
            $clone->lock('of the clone', 600)->get();
            $original->put('k', 'v', 600);
        });
        // Outside a request too, and there the original has what boot gave it.
        $clone = clone $this->app->make('cache')->store();
        $clone->getStore()->setConnection($this->db->connectUsing('c', $this->settings('c')));
        $clone->put('k', 'v', 600);
        $this->app->make('cache')->put('l', 'v', 600);

        $this->assertSame(['central' => 2, 'a' => 1, 'b' => 0, 'c' => 1], $this->rows('cache'));
        $this->assertSame(['central' => 0, 'a' => 0, 'b' => 1, 'c' => 0], $this->rows('cache_locks'));
    }

    public function test_a_clone_of_the_batch_repository_has_a_connection_of_its_own(): void
    {
        $this->startWorker();

        $this->request(function () {
            $original = $this->app->make(BatchRepository::class);
            $clone = clone $original;
            $clone->setConnection($this->db->connectUsing('a', $this->settings('a')));

            foreach ([$clone, $original] as $repository) {
                $repository->store(new PendingBatch($this->app, collect()));
            }
        });

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows('job_batches'));
    }

    /** What a subclass or a package that clones the queue can do; Laravel itself gives it no setter. */
    public function test_a_clone_of_the_queue_has_a_connection_of_its_own(): void
    {
        $this->startWorker();

        $this->request(function () {
            $original = $this->app->make('queue')->connection();
            $clone = clone $original;
            $connection = $this->db->connectUsing('a', $this->settings('a'));
            (function () use ($connection) {
                $this->database = $connection;
            })->bindTo($clone, DatabaseQueue::class)();
            $clone->pushRaw('j');
            $original->pushRaw('j');
        });

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows('jobs'));
    }

    /** The worker's own code, as a timer is, must not get the connection of the request that built the service. */
    #[DataProvider('services')]
    public function test_the_workers_own_code_after_a_tenant_built_the_service(string $table, Closure $write): void
    {
        $this->startWorker();
        $this->request(function () use ($write) {
            $this->switchTo('a');
            $write($this, 'a');
        });
        $write($this, 'worker');

        $this->assertSame(['central' => 1, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows($table));
    }

    /** In artisan and in a queue worker each service has the connection object it was built with, as in Laravel. */
    #[DataProvider('services')]
    public function test_outside_a_worker_the_service_keeps_its_connection(string $table, Closure $write): void
    {
        $this->startWorker(serve: false);
        $write($this, 'first');
        $this->app->make('config')->set('database.connections.t', $this->settings('a'));
        $this->db->setDefaultConnection('t');
        $write($this, 'second');

        $this->assertSame([true, 0], [$this->rows($table)['central'] > 0, $this->rows($table)['a']]);
    }

    public function test_the_applications_own_classes_are_left_working(): void
    {
        $this->startWorker(late: [OwnDatabaseServicesProvider::class]);

        $classes = $this->request(function () {
            foreach (self::services() as [, $write]) {
                $write($this, 'a');
            }

            return [
                $this->app->make('cache')->store()->getStore()::class,
                $this->app->make('queue')->connection()::class,
                $this->app->make(BatchRepository::class)::class,
                $this->app->make('auth.password')::class,
            ];
        });

        $this->assertSame([OwnStore::class, OwnQueue::class, OwnBatchRepository::class, OwnBrokerManager::class], $classes);

        foreach (self::services() as [$table]) {
            $this->assertSame(1, $this->rows($table)['central'], $table);
        }
    }

    /** What the managers keep for the worker is refused when it keeps a request's connection. */
    public function test_the_applications_own_store_and_queue_refuse_the_tenant_after_the_first(): void
    {
        $this->startWorker(late: [OwnDatabaseServicesProvider::class]);

        foreach (['cache', 'queue'] as $service) {
            [$table, $write] = self::services()[$service];
            $switched = fn (string $tenant) => fn () => [$this->switchTo($tenant), $write($this, $tenant)];
            $this->request($switched('a'));

            try {
                $this->request($switched('b'));
                $this->fail("$service of tenant b was accepted");
            } catch (\Spawn\Laravel\Database\ForeignConnectionException) {
                $this->assertSame(['central' => 0, 'a' => 1, 'b' => 0, 'c' => 0], $this->rows($table));
            }
        }
    }

    /** The remedy of known issue 20. */
    public function test_an_own_store_and_queue_that_ask_for_their_connection_follow_the_tenant(): void
    {
        $this->startWorker(late: [FollowingServicesProvider::class]);

        foreach (['cache', 'cache lock', 'queue'] as $service) {
            [$table, $write] = self::services()[$service];

            foreach (['a', 'b', null] as $tenant) {
                $this->request(function () use ($tenant, $write) {
                    if ($tenant !== null) {
                        $this->switchTo($tenant);
                    }

                    $write($this, $tenant ?? 'central');
                });
            }

            $this->assertSame(['central' => 1, 'a' => 1, 'b' => 1, 'c' => 0], $this->rows($table), $service);
        }
    }

    public function test_a_cache_manager_of_the_applications_own_keeps_its_driver(): void
    {
        $this->startWorker(late: [OwnCacheManagerProvider::class]);

        $this->assertSame(OwnStore::class, $this->request(fn () => $this->app->make('cache')->store()->getStore()::class));
    }

    /** A broker manager the application put in as an object has no binding to build another one from. */
    public function test_a_broker_manager_the_application_put_in_stays(): void
    {
        $own = null;
        $this->startWorker(atBoot: function ($app) use (&$own) {
            $app->offsetUnset('auth.password');
            $app->instance('auth.password', $own = new OwnBrokerManager($app));
        });

        $this->assertSame($own, $this->request(fn () => $this->app->make('auth.password')));
    }
}

class OwnStore extends DatabaseStore
{
}

class OwnQueue extends DatabaseQueue
{
}

class FollowingStore extends DatabaseStore
{
    protected $connection {
        get => DB::connection('tenant');
        set {
        }
    }
}

class FollowingQueue extends DatabaseQueue
{
    protected $database {
        get => DB::connection('tenant');
        set {
        }
    }
}

class FollowingServicesProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make('cache')->extend('database', fn ($app, array $config) => $app->make('cache')->repository(
            new FollowingStore($app->make('db')->connection(), $config['table']),
            $config,
        ));
        $this->app->make('queue')->addConnector('database', fn () => new class($this->app->make('db')) extends DatabaseConnector {
            public function connect(array $config)
            {
                return new FollowingQueue($this->connections->connection(), $config['table'], $config['queue']);
            }
        });
    }
}

class OwnBatchRepository extends DatabaseBatchRepository
{
}

class OwnBrokerManager extends PasswordBrokerManager
{
}

class OwnCacheManager extends CacheManager
{
    protected function createDatabaseDriver(array $config)
    {
        return $this->repository(new OwnStore($this->app['db']->connection(), $config['table']), $config);
    }
}

class OwnCacheManagerProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('cache', fn ($app) => new OwnCacheManager($app));
    }
}

class OwnDatabaseServicesProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('auth.password', fn ($app) => new OwnBrokerManager($app));
        $this->app->singleton(DatabaseBatchRepository::class, fn ($app) => new OwnBatchRepository(
            $app->make(\Illuminate\Bus\BatchFactory::class),
            $app->make('db')->connection(),
            'job_batches',
        ));
    }

    public function boot(): void
    {
        $this->app->make('cache')->extend('database', fn ($app, array $config) => $app->make('cache')->repository(
            new OwnStore($app->make('db')->connection(), $config['table']),
            $config,
        ));
        $this->app->make('queue')->addConnector('database', fn () => new class($this->app->make('db')) extends DatabaseConnector {
            public function connect(array $config)
            {
                return new OwnQueue($this->connections->connection(), $config['table'], $config['queue']);
            }
        });
    }
}
