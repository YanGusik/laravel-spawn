<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Connectors\ConnectionFactory;
use PDO;
use Spawn\Laravel\Database\PoolAttributes;
use Spawn\Laravel\Database\PoolInitSql;
use Spawn\Laravel\Foundation\WorkerBootstrap;

/**
 * The session statements of a connection reach every pooled connection, not only the one that
 * ran them (#85, finding 17). The statements are the connector's own, recorded; the pool runs
 * them through PDO::ATTR_POOL_INIT_SQL.
 */
class PoolInitSqlTest extends AsyncTestCase
{
    private function statements(array $config): array
    {
        return PoolInitSql::forConnection(new ConnectionFactory(new Container()), $config);
    }

    public function test_mysql_session_settings_are_the_connectors_own(): void
    {
        $this->assertSame([
            'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED;',
            "SET NAMES 'utf8mb4' COLLATE 'utf8mb4_unicode_ci', time_zone='+03:00', SESSION sql_mode='NO_ENGINE_SUBSTITUTION';",
        ], $this->statements([
            'driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
            'timezone' => '+03:00', 'strict' => false, 'isolation_level' => 'READ COMMITTED',
        ]));
    }

    public function test_strict_mode_follows_a_configured_version_without_a_connection(): void
    {
        $statements = $this->statements(['driver' => 'mysql', 'strict' => true, 'version' => '5.7.40']);

        $this->assertStringContainsString('NO_AUTO_CREATE_USER', $statements[0]);
    }

    public function test_mariadb_strict_mode_needs_no_version(): void
    {
        $statements = $this->statements(['driver' => 'mariadb', 'strict' => true]);

        $this->assertStringNotContainsString('NO_AUTO_CREATE_USER', $statements[0]);
    }

    public function test_postgres_session_settings(): void
    {
        $this->assertSame([
            'set session characteristics as transaction isolation level serializable',
            "set time zone 'UTC'",
            'set search_path to "app"',
            "set synchronous_commit to 'off'",
        ], $this->statements([
            'driver' => 'pgsql', 'isolation_level' => 'serializable', 'timezone' => 'UTC',
            'search_path' => 'app', 'synchronous_commit' => 'off',
        ]));
    }

    public function test_sqlite_pragmas(): void
    {
        $this->assertSame(
            ['pragma foreign_keys = 1', 'pragma busy_timeout = 1234'],
            $this->statements(['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true, 'busy_timeout' => 1234])
        );
    }

    /** A connector the application extended past what the recorder answers keeps Laravel's own behaviour. */
    public function test_a_connector_the_recorder_cannot_follow_is_left_alone(): void
    {
        $container = new Container();
        $container->bind('db.connector.mysql', fn () => new class extends \Illuminate\Database\Connectors\MySqlConnector {
            protected function configureConnection(PDO $connection, array $config)
            {
                $connection->query('select 1');
            }
        });

        $log = ini_set('error_log', '/dev/null');

        try {
            $this->assertSame([], PoolInitSql::forConnection(new ConnectionFactory($container), ['driver' => 'mysql']));
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
        }
    }

    public function test_the_applications_own_init_statements_stay_first(): void
    {
        if (PoolAttributes::initSql() === null) {
            $this->markTestSkipped('This build has no PDO::ATTR_POOL_INIT_SQL.');
        }

        $app = $this->appWithConfig([
            'async' => ['db_pool' => ['enabled' => true]],
            'database' => ['connections' => ['mysql' => [
                'driver' => 'mysql', 'timezone' => '+03:00',
                'options' => [PoolAttributes::initSql() => ['SET @app = 1']],
            ]]],
        ]);
        $app->singleton('db.factory', fn ($app) => new ConnectionFactory($app));

        WorkerBootstrap::run($app);

        $options = $app->make('config')->get('database.connections.mysql.options');

        $this->assertSame(['SET @app = 1', "SET time_zone='+03:00';"], $options[PoolAttributes::initSql()]);
    }

    public function test_a_connection_without_settings_has_none(): void
    {
        $this->assertSame([], $this->statements(['driver' => 'mysql']));
    }

    /** The worker puts the statements on the connection's pool options. */
    public function test_the_worker_passes_them_to_the_pool(): void
    {
        if (PoolAttributes::initSql() === null) {
            $this->markTestSkipped('This build has no PDO::ATTR_POOL_INIT_SQL.');
        }

        $app = $this->appWithConfig([
            'async' => ['db_pool' => ['enabled' => true]],
            'database' => ['connections' => ['mysql' => ['driver' => 'mysql', 'timezone' => '+03:00']]],
        ]);
        $app->singleton('db.factory', fn ($app) => new ConnectionFactory($app));

        WorkerBootstrap::run($app);

        $options = $app->make('config')->get('database.connections.mysql.options');

        $this->assertSame(["SET time_zone='+03:00';"], $options[PoolAttributes::initSql()]);
    }

    /**
     * Through the worker and Laravel's own connector, as a request reaches it: before, the
     * connector's pragma reached the one slot that ran it and the others had SQLite's default.
     */
    public function test_a_pooled_laravel_connection_carries_its_settings_on_every_slot(): void
    {
        if (PoolAttributes::initSql() === null || ! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('needs pdo_sqlite and PDO::ATTR_POOL_INIT_SQL');
        }

        $file = tempnam(sys_get_temp_dir(), 'spawn-init-sql');
        $app = $this->appWithConfig([
            'async' => ['db_pool' => ['enabled' => true, 'min' => 0, 'max' => 3, 'healthcheck_interval' => 0]],
            'database' => ['connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $file, 'busy_timeout' => 4321]]],
        ]);
        $app->singleton('db.factory', fn ($app) => new ConnectionFactory($app));

        WorkerBootstrap::run($app);

        $config = $app->make('config')->get('database.connections.sqlite');
        $pdo = $app->make('db.factory')->createConnector($config)->connect($config);

        try {
            // A transaction holds its slot while the others take theirs: three slots, not one reused.
            $read = function () use ($pdo): int {
                $pdo->beginTransaction();
                $value = (int) $pdo->query('pragma busy_timeout')->fetchColumn();
                \Async\delay(50);
                $pdo->commit();

                return $value;
            };

            $results = $this->runParallel(['a' => $read, 'b' => $read, 'c' => $read]);

            $this->assertSame(['a' => 4321, 'b' => 4321, 'c' => 4321], $results);
        } finally {
            unset($pdo);
            @unlink($file);
        }
    }

    /**
     * The same on MySQL or MariaDB, where a slot is also reset after use and gets the
     * statements again. Needs SPAWN_TEST_MYSQL_DSN, as PooledLostConnectionTest does.
     */
    public function test_every_pooled_mysql_connection_carries_its_time_zone(): void
    {
        $dsn = getenv('SPAWN_TEST_MYSQL_DSN');

        if (! is_string($dsn) || $dsn === '' || ! extension_loaded('pdo_mysql') || PoolAttributes::initSql() === null) {
            $this->markTestSkipped('needs SPAWN_TEST_MYSQL_DSN, pdo_mysql and PDO::ATTR_POOL_INIT_SQL');
        }

        $statements = $this->statements(['driver' => 'mysql', 'timezone' => '+03:00', 'strict' => false]);
        $pdo = new PDO($dsn, (string) getenv('SPAWN_TEST_MYSQL_USER'), (string) getenv('SPAWN_TEST_MYSQL_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            + PoolAttributes::forPool(['min' => 0, 'max' => 3, 'healthcheck_interval' => 0])
            + [PoolAttributes::initSql() => $statements]);

        $read = function () use ($pdo): string {
            $pdo->beginTransaction();
            // A session change marks the slot for a reset; the reset must bring the zone back.
            $pdo->exec("set @spawn_dirty = 1");
            $zone = (string) $pdo->query('select @@session.time_zone')->fetchColumn();
            \Async\delay(50);
            $pdo->commit();

            return $zone;
        };

        $first = $this->runParallel(['a' => $read, 'b' => $read, 'c' => $read]);
        $again = $this->runParallel(['a' => $read, 'b' => $read, 'c' => $read]);

        $this->assertSame(['a' => '+03:00', 'b' => '+03:00', 'c' => '+03:00'], $first);
        $this->assertSame(['a' => '+03:00', 'b' => '+03:00', 'c' => '+03:00'], $again);
    }

    /** Every slot of a real pool carries the setting, not only the first one used. */
    public function test_every_pooled_sqlite_connection_carries_the_pragmas(): void
    {
        if (PoolAttributes::initSql() === null || ! extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('needs pdo_sqlite and PDO::ATTR_POOL_INIT_SQL');
        }

        $file = tempnam(sys_get_temp_dir(), 'spawn-init-sql');
        $config = ['driver' => 'sqlite', 'database' => $file, 'busy_timeout' => 4321];

        $pdo = new PDO("sqlite:{$file}", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            + PoolAttributes::forPool(['min' => 0, 'max' => 3, 'healthcheck_interval' => 0])
            + [PoolAttributes::initSql() => $this->statements($config)]);

        try {
            // A transaction holds its slot while the others take theirs: three slots, not one reused.
            $read = function () use ($pdo): int {
                $pdo->beginTransaction();
                $value = (int) $pdo->query('pragma busy_timeout')->fetchColumn();
                \Async\delay(50);
                $pdo->commit();

                return $value;
            };

            $results = $this->runParallel(['a' => $read, 'b' => $read, 'c' => $read]);

            $this->assertSame(['a' => 4321, 'b' => 4321, 'c' => 4321], $results);
        } finally {
            unset($pdo);
            @unlink($file);
        }
    }
}
