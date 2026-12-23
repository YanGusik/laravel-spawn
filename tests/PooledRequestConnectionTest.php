<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Database\Connection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

use function Async\await;
use function Async\delay;
use function Async\spawn;

/**
 * The connections a request or a provider registers itself, against a real MySQL or MariaDB: a query suspends there,
 * so coroutines that shared one link would read each other's answers or wait for ever.
 *
 * Needs a server: the variables of {@see PooledLostConnectionTest}. Skipped without them.
 */
class PooledRequestConnectionTest extends AsyncTestCase
{
    use BootsTenantWorker {
        setUp as private createDatabases;
    }

    protected function setUp(): void
    {
        $this->createDatabases();

        if ((string) getenv('SPAWN_TEST_MYSQL_DSN') === '' || ! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('needs SPAWN_TEST_MYSQL_DSN and pdo_mysql');
        }
    }

    /** @return array<string, mixed> */
    private static function mysql(): array
    {
        parse_str(strtr(substr((string) getenv('SPAWN_TEST_MYSQL_DSN'), strlen('mysql:')), ';', '&'), $dsn);

        return [
            'driver' => 'mysql',
            'host' => $dsn['host'] ?? '127.0.0.1',
            'port' => $dsn['port'] ?? 3306,
            'database' => $dsn['dbname'],
            'username' => (string) getenv('SPAWN_TEST_MYSQL_USER'),
            'password' => (string) getenv('SPAWN_TEST_MYSQL_PASSWORD'),
            'timezone' => '+03:00',
            'prefix' => '',
        ];
    }

    /** @return array<int, int> three answers to $number, each after a wait on the server */
    private static function ask(Connection $connection, int $number): array
    {
        $answers = [];

        for ($i = 0; $i < 3; $i++) {
            $answers[] = (int) $connection->selectOne("select sleep(0.01), $number as n")->n;
        }

        return $answers;
    }

    /** @return array<string, array{callable(self): Connection}> */
    public static function ownConnections(): array
    {
        return [
            'build()' => [fn (self $test) => $test->db->build(self::mysql())],
            'connectUsing()' => [fn (self $test) => $test->db->connectUsing('t', self::mysql())],
            'config()' => [function (self $test) {
                $test->app->make('config')->set('database.connections.t', self::mysql());

                return $test->db->connection('t');
            }],
        ];
    }

    #[DataProvider('ownConnections')]
    public function test_two_coroutines_of_a_request_query_at_once(callable $make): void
    {
        $this->startWorker();

        $answers = $this->request(function () use ($make) {
            $connection = $make($this);
            $connection->select('select 1');
            $first = spawn(fn () => self::ask($connection, 1));
            $second = spawn(fn () => self::ask($connection, 2));

            return [await($first), await($second)];
        });

        $this->assertSame([[1, 1, 1], [2, 2, 2]], $answers);
    }

    #[DataProvider('ownConnections')]
    public function test_a_link_the_server_closed_comes_back_with_its_settings(callable $make): void
    {
        $this->startWorker();

        $result = $this->request(function () use ($make) {
            $connection = $make($this);
            $session = fn () => $connection->selectOne('select connection_id() as id, @@session.time_zone as zone');
            $before = $session();

            $admin = new PDO(getenv('SPAWN_TEST_MYSQL_DSN'), getenv('SPAWN_TEST_MYSQL_USER'), getenv('SPAWN_TEST_MYSQL_PASSWORD'));
            $admin->exec('kill '.$before->id);
            delay(20);
            $after = $session();
            $connection->reconnect();

            return [$before->zone, $after->zone, $after->id !== $before->id, $session()->zone];
        });

        $this->assertSame(['+03:00', '+03:00', true, '+03:00'], $result);
    }

    /** @return array<string, array{callable(self): Connection}> */
    public static function bootConnections(): array
    {
        return [
            'build()' => [fn (self $test) => $test->db->build(['name' => 'reports'] + self::mysql())],
            'connectUsing()' => [fn (self $test) => $test->db->connectUsing('reports', self::mysql())],
        ];
    }

    #[DataProvider('bootConnections')]
    public function test_requests_query_a_connection_registered_at_boot_at_once(callable $register): void
    {
        $this->startWorker(atBoot: fn () => $register($this));

        $request = fn (int $number) => fn () => self::ask($this->db->connection('reports'), $number);

        $this->assertSame(
            [[1, 1, 1], [2, 2, 2], [3, 3, 3], [4, 4, 4]],
            $this->requests([$request(1), $request(2), $request(3), $request(4)]),
        );
    }
}
