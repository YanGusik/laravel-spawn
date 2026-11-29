<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use PDO;
use Spawn\Laravel\Database\AsyncMySqlConnection;
use Spawn\Laravel\Database\PoolAttributes;

/**
 * What the real PDO pool throws when the link it opens is refused, and what the connection does with it.
 * Needs pdo_mysql and the PDO pool, and no server: the port is one nothing listens on.
 */
class PoolAcquireFailureTest extends AsyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('pdo_mysql') || ! defined('PDO::ATTR_POOL_ENABLED')) {
            $this->markTestSkipped('needs pdo_mysql and the PDO pool');
        }
    }

    private function poolOnAClosedPort(): PDO
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
        fclose($server);

        return new PDO("mysql:host=127.0.0.1;port=$port;dbname=x", 'u', 'p', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            + PoolAttributes::forPool(['min' => 0, 'max' => 2, 'healthcheck_interval' => 0]));
    }

    public function test_a_refused_link_is_asked_for_again_on_the_same_pool(): void
    {
        $reconnects = 0;
        $connection = new AsyncMySqlConnection($this->poolOnAClosedPort(), 'x', '', ['name' => 'mysql', 'driver' => 'mysql']);
        $connection->setReconnector(function (Connection $connection) use (&$reconnects) {
            $reconnects++;
            $connection->setPdo($this->poolOnAClosedPort());
        });
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                try {
                    $connection->statement('select 1');

                    return [];
                } catch (QueryException $e) {
                    return [$e->getPrevious()->getMessage(), $e->getPrevious()->getPrevious()?->getMessage()];
                }
            },
        ]);

        $this->assertSame([
            'SQLSTATE[HY000]: General error: Failed to acquire connection from pool',
            'SQLSTATE[HY000] [2002] Connection refused',
        ], $results['a']);
        $this->assertSame(0, $reconnects, 'the pool was replaced');
    }
}
