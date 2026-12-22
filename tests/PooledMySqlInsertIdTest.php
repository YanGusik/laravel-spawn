<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Container\Container;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\MySqlConnection;
use Illuminate\Events\Dispatcher;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Spawn\Laravel\Database\AsyncMariaDbConnection;
use Spawn\Laravel\Database\AsyncMySqlConnection;
use Spawn\Laravel\Database\PoolAttributes;

use function Async\delay;

/**
 * The id of an inserted row against a real MySQL or MariaDB behind the PDO pool. Laravel keeps it on the
 * connection, which every request of the worker shares, until insertGetId() reads it.
 *
 * Needs a server: the variables of {@see PooledLostConnectionTest}. Skipped without them.
 */
class PooledMySqlInsertIdTest extends AsyncTestCase
{
    private PDO $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if ((string) getenv('SPAWN_TEST_MYSQL_DSN') === '' || ! extension_loaded('pdo_mysql') || ! defined('PDO::ATTR_POOL_ENABLED')) {
            $this->markTestSkipped('needs SPAWN_TEST_MYSQL_DSN, pdo_mysql and the PDO pool');
        }

        $this->admin = $this->pdo();
        $this->admin->exec('drop table if exists spawn_insert_id');
        $this->admin->exec('create table spawn_insert_id (id int auto_increment primary key, name varchar(20)) auto_increment = 41');
    }

    protected function tearDown(): void
    {
        if (isset($this->admin)) {
            $this->admin->exec('drop table if exists spawn_insert_id');
        }

        parent::tearDown();
    }

    private function pdo(array $options = []): PDO
    {
        return new PDO(
            getenv('SPAWN_TEST_MYSQL_DSN'),
            (string) getenv('SPAWN_TEST_MYSQL_USER'),
            (string) getenv('SPAWN_TEST_MYSQL_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION] + $options,
        );
    }

    /** @param  class-string<AsyncMySqlConnection|AsyncMariaDbConnection>  $class */
    private function pooled(string $class): MySqlConnection
    {
        $pool = $this->pdo(PoolAttributes::forPool(['min' => 1, 'max' => 4, 'healthcheck_interval' => 0]));

        $connection = new $class($pool, 'spawn', '', ['name' => 'mysql', 'driver' => 'mysql']);
        $connection->bootCompleted();

        return $connection;
    }

    /** @return array<string, array{class-string}> */
    public static function connections(): array
    {
        return ['mysql' => [AsyncMySqlConnection::class], 'mariadb' => [AsyncMariaDbConnection::class]];
    }

    /** A QueryExecuted listener runs between the insert and the read of its id, and may suspend. */
    #[DataProvider('connections')]
    public function test_two_requests_inserting_at_once_get_their_own_ids(string $class): void
    {
        $connection = $this->pooled($class);
        $connection->setEventDispatcher($events = new Dispatcher());
        $events->listen(QueryExecuted::class, static fn () => delay(50));

        $insert = static fn (string $name) => static fn () => $connection->table('spawn_insert_id')->insertGetId(['name' => $name]);

        $ids = $this->runParallel(['a' => $insert('a'), 'b' => $insert('b')]);
        $rows = $this->admin->query('select name, id from spawn_insert_id order by name')->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertSame(array_map('intval', $rows), $ids);
    }

    #[DataProvider('connections')]
    public function test_the_connection_tells_a_request_the_id_of_its_own_raw_insert(string $class): void
    {
        $connection = $this->pooled($class);

        $ids = $this->runParallel([
            'a' => static function () use ($connection) {
                $connection->insert('insert into spawn_insert_id (name) values (?)', ['a']);
                delay(100);

                return $connection->getLastInsertId();
            },
            'b' => static function () use ($connection) {
                delay(50);
                $connection->insert('insert into spawn_insert_id (name) values (?)', ['b']);

                return $connection->getLastInsertId();
            },
        ]);

        $this->assertSame(['a' => '41', 'b' => '42'], $ids);
    }

    #[DataProvider('connections')]
    public function test_outside_async_mode_the_id_is_laravels(string $class): void
    {
        Container::setInstance(null);

        $connection = new $class($this->pdo(), 'spawn', '', ['name' => 'mysql', 'driver' => 'mysql']);

        $this->assertSame(41, $connection->table('spawn_insert_id')->insertGetId(['name' => 'new']));
        $this->assertSame('41', $connection->getLastInsertId());
    }
}
