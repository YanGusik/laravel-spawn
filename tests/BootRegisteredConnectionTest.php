<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

use function Async\delay;

/**
 * What the providers register on the database manager at boot is the worker's: every request has it, behind the pool
 * as the configured connections are.
 */
class BootRegisteredConnectionTest extends AsyncTestCase
{
    use BootsTenantWorker;

    /** @return array<string, array{callable(self): Connection}> the ways to register a connection `reports` on database a */
    public static function registrations(): array
    {
        return [
            'connectUsing()' => [fn (self $test) => $test->db->connectUsing('reports', $test->settings('a'))],
            'build()' => [fn (self $test) => $test->db->build(['name' => 'reports'] + $test->settings('a'))],
        ];
    }

    #[DataProvider('registrations')]
    public function test_every_request_has_the_connection_and_a_link_of_its_own(callable $register): void
    {
        $this->startWorker(atBoot: fn () => $register($this));

        $request = function () {
            $connection = $this->db->connection('reports');
            $level = $connection->transactionLevel();
            $connection->beginTransaction();
            $before = $connection->table('who')->count();
            delay(10);
            $connection->rollBack();

            return [$level, $before, $connection->getPdo()->getAttribute(constant('PDO::ATTR_POOL_ENABLED')), $this->who('reports')];
        };

        $this->assertSame(
            [[0, 1, true, 'a'], [0, 1, true, 'a'], [0, 1, true, 'a']],
            $this->requests([$request, $request, $request]),
        );
    }

    /** The session statements of Laravel's connector reach every link of the pool. */
    #[DataProvider('registrations')]
    public function test_the_links_run_with_the_registered_settings(callable $register): void
    {
        $this->startWorker(atBoot: fn () => $register($this));

        $timeout = function () {
            $connection = $this->db->connection('reports');
            $connection->beginTransaction();
            $timeout = (int) current((array) $connection->selectOne('pragma busy_timeout'));
            delay(10);
            $connection->rollBack();

            return $timeout;
        };

        $this->assertSame([1000, 1000], $this->requests([$timeout, $timeout]));
    }

    #[DataProvider('registrations')]
    public function test_a_request_replaces_it_for_itself_and_cannot_remove_it(callable $register): void
    {
        $this->startWorker(atBoot: fn () => $register($this));

        $results = $this->requests([
            'purging' => function () {
                $worker = $this->db->connection('reports');
                $this->db->purge('reports');

                return [$this->who('reports'), $this->db->connection('reports') === $worker];
            },
            'forcing' => function () {
                $this->db->connectUsing('reports', $this->settings('b'), force: true);
                delay(20);

                return $this->who('reports');
            },
            'not forcing' => function () {
                try {
                    $this->db->connectUsing('reports', $this->settings('b'));
                } catch (RuntimeException $e) {
                    return $e->getMessage();
                }
            },
            'reading' => function () {
                delay(10);

                return $this->who('reports');
            },
        ]);

        $this->assertSame([
            'purging' => ['a', true],
            'forcing' => 'b',
            'not forcing' => 'Cannot establish connection [reports] because another connection with that name already exists.',
            'reading' => 'a',
        ], $results);
        $this->assertSame('a', $this->request(fn () => $this->who('reports')));
    }

    #[DataProvider('registrations')]
    public function test_a_lost_link_comes_back_to_the_registered_database(callable $register): void
    {
        $this->startWorker(atBoot: fn () => $register($this));

        $lose = function () {
            $connection = $this->db->connection('reports');
            $connection->disconnect();
            $names = [$this->who('reports')];
            $connection->reconnect();

            return [...$names, $this->who('reports'), $this->db->connection('reports') === $connection];
        };

        $this->assertSame(['a', 'a', true], $this->request($lose));
        // And in the worker's own code, outside any request.
        $this->assertSame(['a', 'a', true], $lose());
    }

    /** Copied settings carry the name of the connection they come from. */
    public function test_a_lost_link_of_copied_settings_comes_back_to_the_registered_database(): void
    {
        $this->startWorker(atBoot: fn () => $this->db->connectUsing(
            'reports',
            ['database' => $this->file('a')] + $this->db->connection('tenant')->getConfig(),
        ));

        $this->assertSame(['a', 'central'], $this->request(function () {
            $this->db->connection('reports')->reconnect();

            return [$this->who('reports'), $this->who()];
        }));
    }

    public function test_a_configured_name_replaced_at_boot_follows_a_requests_switch(): void
    {
        $this->startWorker(atBoot: fn () => $this->db->connectUsing('tenant', $this->settings('a'), force: true));

        $this->assertSame(['a', 'b'], $this->request(function () {
            $before = $this->who();
            $this->switchTo('b');

            return [$before, $this->who()];
        }));
        $this->assertSame('a', $this->request(fn () => $this->who()));
    }

    /** Laravel keeps the settings of build() through a purge and has none of connectUsing(). */
    public function test_one_the_provider_purged_again(): void
    {
        $this->startWorker(atBoot: function () {
            $this->db->build(['name' => 'built'] + $this->settings('a'));
            $this->db->connectUsing('connected', $this->settings('a'));
            $this->db->purge('built');
            $this->db->purge('connected');
        });

        $this->assertSame('a', $this->request(fn () => $this->who('built')));
        $this->expectException(InvalidArgumentException::class);
        $this->request(fn () => $this->db->connection('connected'));
    }

    public function test_one_the_pool_cannot_take_stays_as_boot_left_it(): void
    {
        $log = ini_set('error_log', $file = tempnam(sys_get_temp_dir(), 'spawn'));

        try {
            $this->startWorker(atBoot: function () {
                $connection = $this->db->connectUsing('reports', ['driver' => 'sqlite', 'database' => ':memory:']);
                $connection->statement('create table who (name text)');
                $connection->table('who')->insert(['name' => 'in memory']);
            });

            $this->assertSame('in memory', $this->request(fn () => $this->who('reports')));
            $this->assertStringContainsString("connection 'reports', registered at boot, cannot be pooled", file_get_contents($file));
        } finally {
            ini_set('error_log', $log);
            unlink($file);
        }
    }

    public function test_a_query_duration_handler_of_boot_moves_to_the_pooled_connection(): void
    {
        $fired = 0;
        $this->startWorker(atBoot: function () use (&$fired) {
            $this->db->connectUsing('reports', $this->settings('a'))->whenQueryingForLongerThan(-1, function () use (&$fired) {
                $fired++;
            });
        });

        $this->request(fn () => $this->who('reports'));

        $this->assertSame(1, $fired);
    }

    /** Package discovery registers providers by name, and most names come before this package's. */
    public function test_what_an_earlier_provider_registered_is_kept(): void
    {
        EarlyDatabaseProvider::$settings = $this->settings('a');

        $this->startWorker(
            early: [EarlyDatabaseProvider::class],
            config: ['database' => ['default' => 'tenant', 'connections' => [
                'tenant' => $this->settings('central'),
                'custom' => ['driver' => 'custom', 'database' => $this->file('b')],
            ]]],
        );

        $names = fn () => [$this->who(), $this->who('custom'), $this->who('early'), $this->who('built')];

        $this->assertSame([$this->db, ['central', 'b', 'a', 'a']], [DB::getFacadeRoot(), $this->request($names)]);
        $this->assertSame(
            [['central', 'b', 'a', 'a'], ['central', 'b', 'a', 'a']],
            $this->requests([$names, $names]),
        );
    }
}

class EarlyDatabaseProvider extends ServiceProvider
{
    /** @var array<string, mixed> */
    public static array $settings;

    public function register(): void
    {
        DB::extend('custom', fn (array $config, string $name) => $this->app->make('db.factory')
            ->make(['driver' => 'sqlite'] + $config, $name));
        DB::connection('tenant')->select('select 1');
        DB::connectUsing('early', self::$settings);
        DB::build(['name' => 'built'] + self::$settings);
    }
}
