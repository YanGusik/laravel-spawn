<?php

namespace Spawn\Laravel\Tests;

use Async\AsyncCancellation;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;
use Redis;
use RedisException;
use Spawn\Laravel\Redis\AsyncPhpRedisConnection;
use Spawn\Laravel\Redis\AsyncPhpRedisConnector;
use Throwable;

use function Async\await;
use function Async\delay;
use function Async\spawn;

/**
 * A Redis command whose reply never came whole: its coroutine was cancelled, by a client that hung up for one,
 * or the read timed out. A cancelled command is not run again, and what is left of the reply reaches nobody.
 *
 * The server holds its replies back with CLIENT PAUSE, so the read is known to be under way.
 */
class RedisCutReplyTest extends AsyncTestCase
{
    private Redis $admin;

    protected function setUp(): void
    {
        parent::setUp();

        if (! extension_loaded('redis') || ! method_exists(Redis::class, 'getPool')) {
            $this->markTestSkipped('phpredis is not the TrueAsync build (no Redis::getPool()).');
        }

        $admin = new Redis();

        try {
            $up = @$admin->connect('127.0.0.1', 6379, 0.5);
        } catch (Throwable) {
            $up = false;
        }

        if (! $up) {
            $this->markTestSkipped('No Redis server at 127.0.0.1:6379.');
        }

        $this->admin = $admin;
        $this->admin->mset(['spawn_cut:mine' => 'mine', 'spawn_cut:other' => 'other']);
    }

    protected function tearDown(): void
    {
        if (isset($this->admin)) {
            $this->admin->del('spawn_cut:mine', 'spawn_cut:other');
            $this->admin->close();
        }

        gc_collect_cycles();

        parent::tearDown();
    }

    private function connection(array $config = []): AsyncPhpRedisConnection
    {
        $manager = new RedisManager(new Container(), 'phpredis', [
            'default' => ['host' => '127.0.0.1', 'port' => 6379, 'database' => 0] + $config,
        ]);
        $manager->extend('phpredis', fn () => new AsyncPhpRedisConnector([
            'enabled' => true, 'min' => 0, 'max' => 4, 'mux' => 0,
        ]));

        return $manager->connection();
    }

    /**
     * Run $command while the server holds its replies back, cancel it if asked to, and hand back how it ended.
     */
    private function interrupt(AsyncPhpRedisConnection $connection, Closure $command, bool $cancel): Throwable|string
    {
        await(spawn(static fn () => $connection->ping()));
        $this->admin->rawCommand('CLIENT', 'PAUSE', '250', 'ALL');

        $running = spawn(static fn () => $command($connection));
        delay(100);

        if ($cancel) {
            $running->cancel(new AsyncCancellation('the client went away'));
        }

        try {
            await($running);

            return 'finished';
        } catch (Throwable $e) {
            return $e;
        } finally {
            delay(250);
        }
    }

    public function test_a_cancelled_read_is_not_retried(): void
    {
        $ended = $this->inRequest(fn () => $this->interrupt(
            $this->connection(), static fn (AsyncPhpRedisConnection $connection) => $connection->get('spawn_cut:mine'), cancel: true
        ));

        $this->assertInstanceOf(Throwable::class, $ended, 'the cancelled command ran a second time and answered');
    }

    public function test_a_wrapped_cancellation_is_not_a_lost_connection(): void
    {
        $lost = fn (?Throwable $previous): bool => (fn () => $this->causedByLostConnection(
            new RedisException('read error on connection to 127.0.0.1:6379', 0, $previous)
        ))->call($this->connection());

        $this->assertTrue($lost(null));
        $this->assertTrue($lost(new \RuntimeException('some other error')));
        $this->assertFalse($lost(new AsyncCancellation('cancelled')));
        $this->assertFalse($lost(new RedisException('while reading', 0, new AsyncCancellation('cancelled'))));

        if (class_exists(\TrueAsync\HttpException::class)) {
            $this->assertFalse($lost(new \TrueAsync\HttpException('Client closed the request', 499)));
        }
    }
}
