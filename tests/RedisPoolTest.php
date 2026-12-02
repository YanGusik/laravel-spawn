<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Facade;
use Spawn\Laravel\Redis\AsyncPhpRedisConnector;
use Spawn\Laravel\Redis\RedisPool;

class RedisPoolTest extends AsyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is not loaded.');
        }

        if (! method_exists(\Redis::class, 'getPool')) {
            $this->markTestSkipped('phpredis is not the TrueAsync build (no Redis::getPool()).');
        }
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();

        // The manager and its connections hold each other, so a pooled client outlives this
        // test unless the cycle is collected here. Freeing it in the destructor phase is what
        // the extension expects; an image carrying true_async older than the fix for
        // true-async/php-async#274 segfaults at shutdown instead, after the suite has already
        // reported every test as passed.
        gc_collect_cycles();

        parent::tearDown();
    }

    /** Build an app with a Redis manager and the given pool config. */
    private function appWithRedis(array $poolConfig): \Spawn\Laravel\Foundation\AsyncApplication
    {
        $app = $this->createApp();

        $app->instance('config', new Repository([
            'async' => ['redis_pool' => $poolConfig],
            'database' => ['redis' => []],
        ]));

        $app->singleton('redis', fn ($app) => new RedisManager($app, 'phpredis', [
            'default' => [
                'host' => '127.0.0.1',
                'port' => 6379,
                'database' => 0,
            ],
        ]));

        return $app;
    }

    public function test_pooled_client_is_a_template_not_a_live_connection(): void
    {
        $app = $this->appWithRedis(['enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0]);
        RedisPool::configure($app);

        // Resolving must not open a socket: in pool mode the object is a template
        // and connections are opened lazily by the pool.
        $client = $app->make('redis')->connection()->client();

        $this->assertNotNull($client->getPool(), 'The client must be created in pool mode');

        $this->expectException(\RedisException::class);
        $client->connect('127.0.0.1', 6379);
    }

    public function test_pool_is_not_used_when_disabled(): void
    {
        $app = $this->appWithRedis(['enabled' => false]);
        RedisPool::configure($app);

        $connector = (fn () => $this->connector())->call($app->make('redis'));

        $this->assertInstanceOf(PhpRedisConnector::class, $connector);
        $this->assertNotInstanceOf(AsyncPhpRedisConnector::class, $connector);
    }

    public function test_connector_is_replaced_when_enabled(): void
    {
        $app = $this->appWithRedis(['enabled' => true, 'max' => 4]);
        RedisPool::configure($app);

        $connector = (fn () => $this->connector())->call($app->make('redis'));

        $this->assertInstanceOf(AsyncPhpRedisConnector::class, $connector);
    }

    public function test_constructor_options_carry_connection_config(): void
    {
        $connector = new AsyncPhpRedisConnector(['enabled' => true, 'min' => 1, 'max' => 8, 'mux' => 2]);

        $options = (fn (array $config) => $this->constructorOptions($config))->call($connector, [
            'host' => 'redis.internal',
            'port' => 6380,
            'database' => 3,
            'username' => 'app',
            'password' => 'secret',
            'timeout' => 1.5,
            'read_timeout' => 2.5,
        ]);

        $this->assertSame('redis.internal', $options['host']);
        $this->assertSame(6380, $options['port']);
        $this->assertSame(3, $options['database']);
        $this->assertSame(['app', 'secret'], $options['auth']);
        $this->assertSame(1.5, $options['connectTimeout']);
        $this->assertSame(2.5, $options['readTimeout']);
        $this->assertSame(
            ['enabled' => true, 'min' => 1, 'max' => 8, 'mux' => 2],
            $options['pool']
        );
    }

    public function test_serializer_and_prefix_reach_pooled_connections(): void
    {
        if (! $this->serverIsUp()) {
            $this->markTestSkipped('No Redis server at 127.0.0.1:6379.');
        }

        $app = $this->appWithRedis(['enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0]);
        $app->make('config')->set('database.redis', []);

        $manager = $app->make('redis');
        $manager->extend('phpredis', fn () => new AsyncPhpRedisConnector([
            'enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0,
        ]));

        $connection = $manager->connection();
        $client = $connection->client();
        $client->setOption(\Redis::OPT_SERIALIZER, \Redis::SERIALIZER_PHP);
        $client->setOption(\Redis::OPT_PREFIX, 'spawn_pool_test:');

        $results = $this->runParallel([
            'a' => function () use ($client) {
                $client->set('a', ['n' => 1]);
                return $client->get('a');
            },
            'b' => function () use ($client) {
                $client->set('b', ['n' => 2]);
                return $client->get('b');
            },
        ]);

        $this->assertSame(['n' => 1], $results['a']);
        $this->assertSame(['n' => 2], $results['b']);

        $plain = new \Redis();
        $plain->connect('127.0.0.1', 6379, 1.0);
        $this->assertSame(1, $plain->exists('spawn_pool_test:a'));
        $plain->del('spawn_pool_test:a', 'spawn_pool_test:b');
        $plain->close();
    }

    /**
     * The pool's constructor takes the TLS options flat — each key goes to the `ssl` stream
     * context as it is — while Laravel's documented form wraps them in `stream` (or `ssl`).
     * Passed through wrapped, `verify_peer` and the rest never reach the handshake.
     */
    public function test_a_wrapped_tls_context_reaches_the_pool_flat(): void
    {
        $connector = new AsyncPhpRedisConnector(['enabled' => true]);
        $options = fn (array $context) => (fn (array $config) => $this->constructorOptions($config))
            ->call($connector, ['host' => 'tls://redis.internal', 'port' => 6380, 'context' => $context]);

        $flat = ['verify_peer' => false, 'cafile' => '/etc/ca.pem'];

        $this->assertSame($flat, $options(['stream' => $flat])['ssl']);
        $this->assertSame($flat, $options(['ssl' => $flat])['ssl']);
        $this->assertSame($flat, $options($flat)['ssl']);
    }

    /**
     * The pool's multiplexed lanes read their sockets with plain recv(), past the stream's TLS
     * layer, so a TLS connection with lanes reads ciphertext. TLS runs without them.
     */
    public function test_tls_runs_without_multiplexed_lanes(): void
    {
        $connector = new AsyncPhpRedisConnector(['enabled' => true, 'max' => 8, 'mux' => 2]);
        $mux = fn (array $config) => (fn (array $config) => $this->constructorOptions($config))
            ->call($connector, $config)['pool']['mux'];

        $this->assertSame(0, $mux(['host' => 'redis.internal', 'context' => ['stream' => ['verify_peer' => false]]]));
        $this->assertSame(0, $mux(['host' => 'tls://redis.internal']));
        $this->assertSame(0, $mux(['host' => 'redis.internal', 'scheme' => 'tls']));
        $this->assertSame(2, $mux(['host' => 'redis.internal']));
    }

    /**
     * The rate limiter's raw pool opens nothing until a window sends a command: no warm sockets
     * and no multiplexed lanes, whatever the configured pool keeps.
     */
    public function test_the_raw_pool_keeps_no_warm_sockets_and_no_lanes(): void
    {
        $connector = new AsyncPhpRedisConnector(['enabled' => true, 'min' => 3, 'max' => 8, 'mux' => 2]);

        $options = (fn (array $config) => $this->rawConstructorOptions($config))
            ->call($connector, ['host' => 'redis.internal', 'port' => 6380, 'database' => 2]);

        $this->assertSame(['enabled' => true, 'min' => 0, 'max' => 8, 'mux' => 0], $options['pool']);
        $this->assertSame(['redis.internal', 6380, 2], [$options['host'], $options['port'], $options['database']]);
    }

    /**
     * phpredis takes a host starting with `/` for a unix socket only when the port is below 1,
     * and opens 6379 itself for a TCP host with port 0 — which is what the stock connector's
     * missing port amounts to.
     */
    public function test_a_missing_port_leaves_the_choice_to_phpredis(): void
    {
        $connector = new AsyncPhpRedisConnector(['enabled' => true]);
        $port = fn (array $config) => (fn (array $config) => $this->constructorOptions($config))
            ->call($connector, $config)['port'];

        $this->assertSame(0, $port(['host' => '/run/redis/redis.sock']));
        $this->assertSame(0, $port(['host' => '/run/redis/redis.sock', 'port' => null]));
        $this->assertSame(6380, $port(['host' => 'redis.internal', 'port' => 6380]));
    }

    public function test_a_unix_socket_without_a_port_reaches_the_server(): void
    {
        $socket = getenv('SPAWN_TEST_REDIS_SOCKET');

        if (! is_string($socket) || ! file_exists($socket)) {
            $this->markTestSkipped('SPAWN_TEST_REDIS_SOCKET names no Redis unix socket.');
        }

        $manager = new RedisManager(new \Illuminate\Container\Container(), 'phpredis', [
            'default' => ['host' => $socket, 'database' => 0],
        ]);
        $manager->extend('phpredis', fn () => new AsyncPhpRedisConnector([
            'enabled' => true, 'min' => 0, 'max' => 2, 'mux' => 0,
        ]));

        $this->assertTrue((bool) $manager->connection()->ping());
    }

    /**
     * AsyncPhpRedisConnection routes `$client` through a property hook of its own. The day
     * Laravel declares hooks or a type on that property, the subclass stops compiling or stops
     * routing; this is where that is found.
     */
    public function test_laravel_leaves_the_client_property_plain(): void
    {
        $property = new \ReflectionProperty(\Illuminate\Redis\Connections\PhpRedisConnection::class, 'client');

        $this->assertFalse($property->hasHooks());
        $this->assertFalse($property->hasType());
        $this->assertTrue((new \ReflectionProperty(\Spawn\Laravel\Redis\AsyncPhpRedisConnection::class, 'client'))->hasHooks());
    }

    /**
     * A link killed under a coroutine is replaced by the pool on Laravel's retry, and the
     * connection keeps its client: a new one would be a new pool for the whole worker.
     * Needs a pool that replaces a dead link a coroutine still holds: the fork's 0.8.3, the
     * first that says so through Redis::TRUEASYNC_VERSION. An older one rebuilds as before.
     */
    public function test_a_lost_connection_is_retried_on_the_same_pool(): void
    {
        if (! defined('Redis::TRUEASYNC_VERSION') || version_compare(\Redis::TRUEASYNC_VERSION, '0.8.3', '<')) {
            $this->markTestSkipped('phpredis older than the TrueAsync fork 0.8.3 rebuilds the client on a lost connection.');
        }

        if (! $this->serverIsUp()) {
            $this->markTestSkipped('No Redis server at 127.0.0.1:6379.');
        }

        $app = $this->appWithRedis(['enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0]);
        $manager = $app->make('redis');
        $manager->extend('phpredis', fn () => new AsyncPhpRedisConnector([
            'enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0,
        ]));

        $connection = $manager->connection();
        $client = $connection->client();
        // Without retries phpredis reports the dead link instead of reconnecting it itself.
        $client->setOption(\Redis::OPT_MAX_RETRIES, 0);

        $admin = new \Redis();
        $admin->connect('127.0.0.1', 6379, 1.0);

        $results = $this->runParallel([
            'request' => function () use ($connection, $admin) {
                $connection->set('spawn_pool_test:lost', 'v');
                $id = $connection->command('client', ['id']);
                $admin->rawCommand('CLIENT', 'KILL', 'ID', (string) $id);

                return $connection->get('spawn_pool_test:lost');
            },
        ]);

        $this->assertSame('v', $results['request']);
        $this->assertSame($client, $connection->client(), 'the connection must keep its pooled client');

        $admin->del('spawn_pool_test:lost');
        $admin->close();
    }

    /**
     * READONLY comes over a live link to a primary turned replica, which the pool would hand
     * back: the client is rebuilt, so the host is resolved again.
     */
    public function test_readonly_still_rebuilds_the_client(): void
    {
        if (! defined('Redis::TRUEASYNC_VERSION') || version_compare(\Redis::TRUEASYNC_VERSION, '0.8.3', '<')) {
            $this->markTestSkipped('phpredis older than the TrueAsync fork 0.8.3 rebuilds the client on a lost connection.');
        }

        $app = $this->appWithRedis(['enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0]);
        $manager = $app->make('redis');
        $manager->extend('phpredis', fn () => new AsyncPhpRedisConnector([
            'enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0,
        ]));

        $connection = $manager->connection();
        $client = $connection->client();

        (function () {
            $this->causedByLostConnection(new \RedisException("READONLY You can't write against a read only replica."));
            $this->rebuildClient();
        })->call($connection);

        $this->assertNotSame($client, $connection->client());
    }

    private function serverIsUp(): bool
    {
        $probe = new \Redis();

        try {
            return @$probe->connect('127.0.0.1', 6379, 0.5);
        } catch (\Throwable) {
            return false;
        }
    }
}
