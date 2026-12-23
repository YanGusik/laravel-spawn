<?php

namespace Spawn\Laravel\Tests;

use Async\Scope;
use Illuminate\Database\Connection;
use Illuminate\Database\SQLiteConnection;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spawn\Laravel\Database\ForeignConnectionException;
use Spawn\Laravel\Foundation\RequestContext;

use function Async\await;
use function Async\delay;
use function Async\spawn;

/**
 * What a request registers on the database manager itself, with connectUsing(), build() and extend(), is that
 * request's: it reaches everything the request runs, and nothing else.
 */
class RequestRegisteredConnectionTest extends AsyncTestCase
{
    use BootsTenantWorker;

    /** @return array<string, array{callable(self, string): Connection}> the ways to register a connection `t` */
    public static function registrations(): array
    {
        return [
            'connectUsing()' => [fn (self $test, string $database) => $test->db->connectUsing('t', $test->settings($database))],
            'connectUsing(force)' => [fn (self $test, string $database) => $test->db->connectUsing('t', $test->settings($database), force: true)],
            'build()' => [fn (self $test, string $database) => $test->db->build(['name' => 't'] + $test->settings($database))],
        ];
    }

    #[DataProvider('registrations')]
    public function test_requests_one_after_another_register_the_same_name(callable $register): void
    {
        $this->startWorker();

        $names = [];

        foreach (['a', 'b'] as $tenant) {
            $names[] = $this->request(fn () => [self::nameIn($register($this, $tenant)), $this->who('t')]);
        }

        $this->assertSame([['a', 'a'], ['b', 'b']], $names);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Database connection [t] not configured.');
        $this->request(fn () => $this->db->connection('t'));
    }

    #[DataProvider('registrations')]
    public function test_overlapping_requests_register_the_same_name(callable $register): void
    {
        $this->startWorker();

        $tenant = fn (string $name) => function () use ($register, $name) {
            $connection = $register($this, $name);
            delay(20);

            return [self::nameIn($connection), $this->who('t'), array_key_exists('t', $this->db->getConnections())];
        };

        $this->assertSame(
            [
                'a' => ['a', 'a', true],
                'b' => ['b', 'b', true],
                'none' => [false, 'central'],
            ],
            $this->requests([
                'a' => $tenant('a'),
                'b' => $tenant('b'),
                'none' => function () {
                    delay(10);

                    return [array_key_exists('t', $this->db->getConnections()), $this->who()];
                },
            ]),
        );
    }

    public function test_a_worker_keeps_nothing_of_the_connections_requests_build(): void
    {
        $this->startWorker();
        $this->request(fn () => $this->who());

        foreach (['a', 'b', 'c'] as $tenant) {
            $this->request(fn () => self::nameIn($this->db->build($this->settings($tenant))));
        }

        $this->assertSame(['tenant'], array_keys($this->db->getConnections()));
        $this->assertSame([], (fn () => $this->dynamicConnectionConfigurations)->call($this->db));
        $this->assertSame([0, 0, 0], [$this->openFiles('a'), $this->openFiles('b'), $this->openFiles('c')]);
    }

    /** Work a request leaves behind it, as spawned, deferred and after-response work is, runs in its scope. */
    public function test_work_that_outlives_the_response_keeps_the_connection_and_the_last_of_it_closes_it(): void
    {
        $this->startWorker();

        $seen = [];

        gc_disable();

        try {
            $scope = new Scope();
            $scope->spawn(function () use (&$seen) {
                RequestContext::begin();
                $connection = $this->db->connectUsing('t', $this->settings('a'), force: true);

                foreach (['first' => 10, 'last' => 30] as $name => $milliseconds) {
                    spawn(function () use (&$seen, $connection, $name, $milliseconds) {
                        delay($milliseconds);

                        try {
                            $seen[$name] = [$this->who('t'), self::nameIn($connection), $this->openFiles('a') > 0];
                        } catch (\Throwable $e) {
                            $seen[$name] = $e->getMessage();
                        }
                    });
                }

                $this->app->terminating(function () use (&$seen) {
                    $seen['terminating'] = $this->who('t');
                });
                $seen['response'] = self::nameIn($connection);
                $this->app->terminate();
            });

            $this->request(function () {
                delay(5);
                $this->db->connectUsing('t', $this->settings('b'), force: true);
                delay(15);
            });
            $scope->awaitCompletion(\Async\timeout(5000));
            unset($scope);

            $this->assertSame([
                'response' => 'a',
                'terminating' => 'a',
                'first' => ['a', 'a', true],
                'last' => ['a', 'a', true],
            ], $seen);
            $this->assertSame(0, $this->openFiles('a'));
        } finally {
            gc_enable();
        }
    }

    public function test_an_after_response_job_and_a_deferred_callback_use_the_connection(): void
    {
        $this->startWorker(late: [\Illuminate\Bus\BusServiceProvider::class, \Illuminate\Foundation\Providers\FoundationServiceProvider::class]);

        $tenant = fn (string $name) => function () use ($name) {
            $seen = new \ArrayObject();
            $connection = $this->db->connectUsing('t', $this->settings($name), force: true);
            $look = fn (string $name) => function () use ($seen, $connection, $name) {
                $seen[$name] = [$this->who('t'), self::nameIn($connection)];
            };

            $this->app->make(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatchAfterResponse($look('after response'));
            $deferred = \Illuminate\Support\defer($look('deferred'));
            delay(20);
            $this->app->terminate();
            // What the InvokeDeferredCallbacks middleware does once the response is out.
            $this->app->make(\Illuminate\Support\Defer\DeferredCallbackCollection::class)->invoke();
            unset($deferred);

            return $seen->getArrayCopy();
        };

        $this->assertSame(
            [
                'a' => ['after response' => ['a', 'a'], 'deferred' => ['a', 'a']],
                'b' => ['after response' => ['b', 'b'], 'deferred' => ['b', 'b']],
            ],
            $this->requests(['a' => $tenant('a'), 'b' => $tenant('b')]),
        );
    }

    /** @return array<string, array{callable(self): mixed}> */
    public static function foreignUses(): array
    {
        return [
            'a query' => [fn (Connection $connection) => $connection->select('select 1')],
            'a write' => [fn (Connection $connection) => $connection->statement('delete from who')],
            'a cursor' => [fn (Connection $connection) => iterator_to_array($connection->cursor('select 1'))],
            'a transaction' => [fn (Connection $connection) => $connection->transaction(fn () => null)],
            'the PDO' => [fn (Connection $connection) => $connection->getPdo()],
            'the read PDO' => [fn (Connection $connection) => $connection->getReadPdo()],
            'a reconnect' => [fn (Connection $connection) => $connection->reconnect()],
        ];
    }

    #[DataProvider('foreignUses')]
    public function test_the_connection_object_refuses_another_request(callable $use): void
    {
        $this->startWorker();

        $kept = null;
        $errors = $this->requests([
            'owner' => function () use (&$kept) {
                $kept = $this->db->connectUsing('t', $this->settings('a'));
                self::nameIn($kept);
                delay(20);

                return self::nameIn($kept);
            },
            'beside it' => function () use (&$kept, $use) {
                delay(10);

                return self::refusal(fn () => $use($kept));
            },
        ]);
        $errors['after it'] = $this->request(fn () => self::refusal(fn () => $use($kept)));
        $errors['outside any'] = self::refusal(fn () => $use($kept));

        $this->assertSame('a', $errors['owner']);

        foreach (['beside it', 'after it', 'outside any'] as $where) {
            $this->assertStringContainsString('Database connection [t] was made inside another request', $errors[$where], $where);
            $this->assertStringContainsString('scoped()', $errors[$where]);
            $this->assertStringContainsString('DB::connectUsing()', $errors[$where]);
        }

        $this->assertSame(1, (int) (new PDO('sqlite:'.$this->file('a')))->query('select count(*) from who')->fetchColumn());
    }

    /** A tenant's connection of the usual switch, config() and purge(), is one request's as well. */
    public function test_the_connection_of_a_switch_refuses_another_request(): void
    {
        $this->startWorker();

        $kept = $this->request(function () {
            $this->switchTo('a');
            $connection = $this->db->connection('tenant');
            self::nameIn($connection);

            return $connection;
        });

        $this->expectException(ForeignConnectionException::class);
        $this->expectExceptionMessage('[tenant]');
        $this->request(fn () => self::nameIn($kept));
    }

    public function test_a_scope_detached_from_the_request_is_refused(): void
    {
        $this->startWorker();

        $error = $this->request(function () {
            $connection = $this->db->connectUsing('t', $this->settings('a'));
            $error = null;
            $scope = new Scope();
            $scope->spawn(function () use ($connection, &$error) {
                $error = self::refusal(fn () => self::nameIn($connection));
            });
            $scope->awaitCompletion(\Async\timeout(1000));

            return $error;
        });

        $this->assertStringContainsString('Database connection [t]', $error);
    }

    /** One without the package's trait, as a class an application or a package resolves a driver with. */
    public function test_a_connection_class_of_the_applications_own_works_and_refuses_another_request(): void
    {
        $this->startWorker();

        Connection::resolverFor('sqlite', fn (...$arguments) => new class(...$arguments) extends SQLiteConnection {});

        $kept = null;
        $names = $this->requests([
            'owner' => function () use (&$kept) {
                $kept = $this->db->connectUsing('t', $this->settings('a'));
                delay(20);

                return [self::nameIn($kept), $this->who('t')];
            },
            'beside it' => function () use (&$kept) {
                delay(10);

                return self::refusal(fn () => self::nameIn($kept));
            },
        ]);

        $this->assertSame(['a', 'a'], $names['owner']);
        $this->assertStringContainsString('Database connection [t]', $names['beside it']);
        $this->assertStringContainsString(
            'Database connection [t]',
            $this->request(fn () => self::refusal(fn () => $kept->beginTransaction())),
        );
    }

    private static function refusal(callable $use): string
    {
        try {
            $use();
        } catch (ForeignConnectionException $e) {
            return $e->getMessage();
        }

        return 'not refused';
    }

    public function test_the_same_name_twice_without_force_throws(): void
    {
        $this->startWorker();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot establish connection [t]');
        $this->request(function () {
            $this->db->connectUsing('t', $this->settings('a'));
            $this->db->connectUsing('t', $this->settings('b'));
        });
    }

    /** Another request using the configured connection is no reason to refuse this one. */
    public function test_a_configured_name_the_request_has_not_used_is_taken_without_force(): void
    {
        $this->startWorker();
        $this->request(fn () => $this->who());

        $name = $this->request(function () {
            $this->db->connectUsing('tenant', $this->settings('a'));

            return $this->who();
        });

        $this->assertSame(['a', 'central'], [$name, $this->request(fn () => $this->who())]);
    }

    public function test_force_takes_a_configured_name_for_this_request_alone(): void
    {
        $this->startWorker();
        $worker = $this->request(fn () => $this->db->connection('tenant'));

        $results = $this->requests([
            'forcing' => function () {
                $before = $this->who();
                $this->db->connectUsing('tenant', $this->settings('a'), force: true);
                delay(20);

                return [$before, $this->who()];
            },
            'beside it' => function () use ($worker) {
                $before = $this->who();
                delay(10);
                $pdo = $worker->getRawPdo();
                delay(20);

                return [$before, $this->who(), $this->db->connection('tenant') === $worker, $pdo !== null];
            },
        ]);

        $this->assertSame(
            ['forcing' => ['central', 'a'], 'beside it' => ['central', 'central', true, true]],
            $results,
        );
    }

    public function test_force_rolls_back_what_this_coroutine_has_open_on_the_workers_connection(): void
    {
        $this->startWorker();

        $result = $this->request(function () {
            $worker = $this->db->connection('tenant');
            $worker->beginTransaction();
            $worker->table('who')->insert(['name' => 'lost']);
            $this->db->connectUsing('tenant', $this->settings('a'), force: true);

            return [$worker->transactionLevel(), $worker->table('who')->count(), $this->who()];
        });

        $this->assertSame([0, 1, 'a'], $result);
    }

    public function test_building_the_same_connection_twice_leaves_the_first_object_working(): void
    {
        $this->startWorker();

        gc_disable();

        try {
            $result = $this->request(function () {
                $first = $this->db->build($this->settings('a'));
                self::nameIn($first);
                $second = $this->db->build($this->settings('a'));

                return [
                    $first === $second,
                    $this->db->connection($second->getName()) === $second,
                    self::nameIn($second),
                    self::nameIn($first),
                    $this->openFiles('a'),
                ];
            });

            $this->assertSame([false, true, 'a', 'a', 2], $result);
            $this->assertSame(0, $this->openFiles('a'));
        } finally {
            gc_enable();
        }
    }

    public function test_the_connection_comes_back_from_the_settings_it_was_made_with(): void
    {
        $this->startWorker();

        $names = $this->request(function () {
            $connection = $this->db->connectUsing('t', $this->settings('a'));
            $connection->disconnect();
            $names = [self::nameIn($connection)];
            $this->app->make('config')->set('database.connections.t', $this->settings('b'));
            $connection->reconnect();
            $names[] = self::nameIn($connection);
            $this->db->purge('t');

            return [...$names, self::nameIn($connection), $this->who('t')];
        });

        $this->assertSame(['a', 'a', 'a', 'b'], $names);
    }

    /** The settings Laravel's connection answers with carry its own name, and are what an application copies. */
    public function test_settings_copied_from_another_connection_do_not_come_back_as_that_one(): void
    {
        $this->startWorker();

        $names = $this->request(function () {
            // connectUsing() reads no URL, and an application that copies its DATABASE_URL along does not notice.
            $settings = ['database' => $this->file('a'), 'url' => 'sqlite:///'.$this->file('b')] + $this->db->connection('tenant')->getConfig();
            $connection = $this->db->connectUsing('t', $settings);
            $names = [self::nameIn($connection)];
            $connection->reconnect();

            return [...$names, self::nameIn($connection), $this->who('t'), $this->who()];
        });

        $this->assertSame(['a', 'a', 'a', 'central'], $names);
    }

    public function test_reconnect_by_name_keeps_a_connection_no_configuration_has(): void
    {
        $this->startWorker();

        $names = $this->request(function () {
            $connection = $this->db->connectUsing('t', $this->settings('a'));

            return [self::nameIn($this->db->reconnect('t')), $this->db->connection('t') === $connection];
        });

        $this->assertSame(['a', true], $names);
    }

    /** @return array<string, array{callable(self): Connection}> */
    public static function connectionsWrittenFromScratch(): array
    {
        return [
            'build()' => [fn (self $test) => $test->db->build($test->settings('a'))],
            'connectUsing()' => [fn (self $test) => $test->db->connectUsing('t', $test->settings('a'))],
            'config()' => [function (self $test) {
                $test->app->make('config')->set('database.connections.t', $test->settings('a'));

                return $test->db->connection('t');
            }],
        ];
    }

    #[DataProvider('connectionsWrittenFromScratch')]
    public function test_the_coroutines_of_a_request_have_links_of_their_own(callable $make): void
    {
        $this->startWorker();

        $result = $this->request(function () use ($make) {
            $connection = $make($this);
            $connection->beginTransaction();
            $connection->table('who')->insert(['name' => 'uncommitted']);

            $sibling = await(spawn(fn () => [
                $connection->transactionLevel(),
                $connection->table('who')->count(),
                $connection->transaction(fn () => (int) current((array) $connection->selectOne('pragma busy_timeout'))),
            ]));
            $connection->rollBack();

            return [
                $sibling,
                $connection->getPdo()->getAttribute(constant('PDO::ATTR_POOL_ENABLED')),
                $connection->getPdo()->getAttribute(constant('PDO::ATTR_POOL_MIN')),
            ];
        });

        $this->assertSame([[0, 1, 1000], true, 0], $result);
    }

    /** @return array<string, array{string}> */
    public static function privateMemory(): array
    {
        return [':memory:' => [':memory:'], 'a named one' => ['file:x?mode=memory']];
    }

    #[DataProvider('privateMemory')]
    public function test_a_database_the_pool_cannot_take_works_without_it(string $database): void
    {
        $this->startWorker();

        $count = fn (Connection $connection) => $connection->statement('create table numbers (n int)')
            && $connection->table('numbers')->insert(['n' => 7])
            ? $connection->table('numbers')->value('n')
            : null;

        $this->assertSame([7, 7], $this->request(function () use ($count, $database) {
            $built = $count($this->db->build(['driver' => 'sqlite', 'database' => $database]));
            // The settings start-up gave the pool's options, turned to a database that cannot have them.
            $this->app->make('config')->set('database.connections.tenant.database', $database);
            $this->db->purge('tenant');

            return [$built, $count($this->db->connection('tenant'))];
        }));
    }

    public function test_the_application_may_refuse_the_pool_for_a_connection(): void
    {
        $this->startWorker();

        $pooled = $this->request(fn () => $this->db
            ->build(['options' => [constant('PDO::ATTR_POOL_ENABLED') => false]] + $this->settings('a'))
            ->getPdo()->getAttribute(constant('PDO::ATTR_POOL_ENABLED')));

        $this->assertFalse($pooled);
    }

    /** The switch of spatie/laravel-multitenancy: the resolver is the connection's, and carries the tenant. */
    public function test_a_resolver_registered_in_a_request_is_that_requests(): void
    {
        $this->startWorker();

        $tenant = fn (string $name) => function () use ($name) {
            $this->db->extend('tenant', fn (array $config, string $connection) => $this->app->make('db.factory')
                ->make(['database' => $this->file($name)] + $config, $connection));
            $this->db->purge('tenant');
            delay(10);
            $names = [$this->who()];
            $this->db->connection('tenant')->reconnect();
            delay(10);

            return [...$names, $this->who()];
        };

        $this->assertSame(['a' => ['a', 'a'], 'b' => ['b', 'b']], $this->requests(['a' => $tenant('a'), 'b' => $tenant('b')]));
        $this->assertSame('central', $this->request(fn () => $this->who()));
    }

    public function test_a_resolver_of_a_driver_and_forgetting_one_are_that_requests(): void
    {
        $this->startWorker(atBoot: fn ($app) => $app->make('db')->extend(
            'tenant',
            fn (array $config, string $name) => $app->make('db.factory')->make(['database' => $this->file('b')] + $config, $name),
        ));

        $results = $this->requests([
            'as booted' => fn () => $this->who(),
            'forgotten' => function () {
                $this->db->forgetExtension('tenant');
                $this->db->purge('tenant');

                return $this->who();
            },
            'by driver' => function () {
                $this->db->forgetExtension('tenant');
                $this->db->extend('sqlite', fn (array $config, string $name) => $this->app->make('db.factory')
                    ->make(['database' => $this->file('c')] + $config, $name));

                return $this->who();
            },
        ]);

        $this->assertSame(['as booted' => 'b', 'forgotten' => 'central', 'by driver' => 'c'], $results);
        $this->assertSame('b', $this->request(fn () => $this->who()));
    }

    /** A resolver may answer with a connection that is already there, and that one is not the request's to close. */
    public function test_a_resolver_answering_with_the_workers_connection(): void
    {
        $this->startWorker();
        $worker = $this->request(fn () => $this->db->connection('tenant'));

        $same = $this->request(function () use ($worker) {
            $this->db->extend('t', fn () => $worker);
            $this->app->make('config')->set('database.connections.t', $this->settings('a'));
            $same = $this->db->connection('t') === $worker;
            $this->db->purge('t');

            return $same;
        });

        $this->assertTrue($same);
        // One of the request's would be closed.
        $this->assertNotNull($worker->getRawPdo());
        $this->assertSame('central', $this->request(fn () => self::nameIn($worker)));
    }

    public function test_a_lookup_that_failed_decides_nothing(): void
    {
        $this->startWorker();

        $probe = fn (string $tenant) => function () use ($tenant) {
            try {
                $this->db->connection('late');
                $this->fail('[late] is not configured yet');
            } catch (InvalidArgumentException) {
            }

            $this->app->make('config')->set('database.connections.late', $this->settings($tenant));

            return $this->who('late');
        };

        $this->assertSame(['a', 'b'], [$this->request($probe('a')), $this->request($probe('b'))]);

        $this->expectException(InvalidArgumentException::class);
        $this->request(fn () => $this->db->connection('late'));
    }

    /** The way stancl/tenancy ends a tenant: the settings go first, and the purge after them. */
    public function test_settings_removed_before_the_purge(): void
    {
        $this->startWorker();

        $names = $this->request(function () {
            $config = $this->app->make('config');
            $names = [];

            foreach (['a', 'b'] as $tenant) {
                $config->set('database.connections.t', $this->settings($tenant));
                $names[] = $this->who('t');
                $config->set('database.connections', ['tenant' => $config->get('database.connections.tenant')]);
                $this->db->purge('t');
            }

            return $names;
        });

        $this->assertSame(['a', 'b'], $names);
    }

    public function test_a_configured_connection_whose_settings_the_request_removed_is_not_configured(): void
    {
        $this->startWorker();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Database connection [tenant] not configured.');
        $this->request(function () {
            $this->app->make('config')->set('database.connections', []);
            $this->db->connection('tenant');
        });
    }

    /** async:dev serves each request in a scope below the server's own, where the pool was warmed up. */
    public function test_requests_below_a_scope_that_used_the_database_are_apart(): void
    {
        $this->startWorker();

        $names = [];
        $server = new Scope();
        $server->spawn(function () use ($server, &$names) {
            $this->who();

            $requests = [];

            foreach (['a', 'b', null] as $tenant) {
                $requests[] = $request = Scope::inherit($server);
                $request->spawn(function () use ($tenant, &$names) {
                    RequestContext::begin();

                    if ($tenant !== null) {
                        $this->switchTo($tenant);
                    }

                    delay(10);
                    $names[$tenant ?? 'none'] = $this->who();
                });
            }

            foreach ($requests as $request) {
                $request->awaitCompletion(\Async\timeout(5000));
            }
        });
        $server->awaitCompletion(\Async\timeout(5000));

        ksort($names);
        $this->assertSame(['a' => 'a', 'b' => 'b', 'none' => 'central'], $names);
    }
}
