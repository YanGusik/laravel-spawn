<?php

namespace Spawn\Laravel\Tests;

use Async\AsyncCancellation;
use Closure;
use Illuminate\Container\Container;
use Illuminate\Redis\RedisManager;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @return array<string, array{Closure, bool}>
     */
    public static function commandsReadInParts(): array
    {
        $eval = static fn ($connection) => $connection->eval('return ARGV[1]', 0, 'secret');
        $raw = static fn ($connection) => $connection->executeRaw(['GET', 'spawn_cut:mine']);
        $scan = static fn ($connection) => $connection->scan(null, ['match' => 'spawn_cut:*']);

        return [
            'eval, cancelled' => [$eval, true],
            'eval, timed out' => [$eval, false],
            'raw command, cancelled' => [$raw, true],
            'raw command, timed out' => [$raw, false],
            'scan, cancelled' => [$scan, true],
            'scan, timed out' => [$scan, false],
        ];
    }

    #[DataProvider('commandsReadInParts')]
    public function test_the_reply_of_an_interrupted_command_reaches_no_other_request(Closure $command, bool $cancel): void
    {
        $connection = $this->connection($cancel ? [] : ['read_timeout' => 0.1]);

        $ended = $this->inRequest(fn () => $this->interrupt($connection, $command, $cancel));
        $this->assertInstanceOf(Throwable::class, $ended);

        $read = static fn () => $connection->get('spawn_cut:other');

        $this->assertSame(['other', 'other', 'other'], [$this->inRequest($read), $this->inRequest($read), $this->inRequest($read)]);
    }

    /** One request's timeout is no reason for the others to lose the reply they wait for. */
    public function test_a_sibling_waiting_for_its_reply_gets_it(): void
    {
        $connection = $this->connection(['read_timeout' => 1.0]);

        $results = $this->runParallel([
            'cancelled' => fn () => $this->interrupt(
                $connection, static fn ($connection) => $connection->eval('return ARGV[1]', 0, 'secret'), cancel: true
            ),
            'sibling' => static function () use ($connection) {
                delay(50);

                return $connection->get('spawn_cut:other');
            },
        ]);

        $this->assertInstanceOf(Throwable::class, $results['cancelled']);
        $this->assertSame('other', $results['sibling']);
    }
}
