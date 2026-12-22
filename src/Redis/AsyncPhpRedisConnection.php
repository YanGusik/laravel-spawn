<?php

namespace Spawn\Laravel\Redis;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Redis;
use RedisException;
use Throwable;

use function Async\coroutine_context;

/**
 * A pooled phpredis connection whose `withoutSerializationOrCompression()` switches the
 * serializer off for the calling coroutine alone.
 *
 * Upstream switches `OPT_SERIALIZER` and `OPT_COMPRESSION` off on the client, runs the callback
 * and switches them back. In pool mode the client is the pool's template, whose options every
 * pooled connection takes on acquire, so while the callback waits on Redis every coroutine of
 * the worker reads and writes without them: cached arrays come back as raw bytes, as `false`,
 * or as a TypeError from `RedisStore`. Laravel's rate limiter makes that call on every
 * throttled request.
 *
 * Here the callback runs against a second pooled template, the raw client, built from the same
 * configuration with the serializer and compression off. `$client` answers with it while the
 * calling coroutine is inside the window, so every method of the connection — commands,
 * pack(), serialized(), compressed(), pipelines, client() — follows without a copy of upstream
 * code. The raw pool has no multiplexed lanes and no warm sockets, and opens its first one when
 * a window first sends a command.
 *
 * A coroutine spawned inside the window does not inherit it: the context is the opener's own,
 * and a child runs with the serializer on.
 */
class AsyncPhpRedisConnection extends PhpRedisConnection
{
    /**
     * The connection's client: the raw one inside this coroutine's window, the configured one
     * everywhere else. Writes — rebuildClient() — replace the configured one.
     *
     * @var \Redis
     */
    protected $client {
        get => $this->openWindows > 0 && coroutine_context()->findLocal($this->windowKey) === true
            ? $this->raw
            : $this->client;
    }

    /** How many coroutines are inside a window right now, so that no other read pays for one. */
    private int $openWindows = 0;

    private Redis $raw;

    /**
     * The window's key in the coroutine's context: a string rather than the connection
     * itself, so that a context outliving the connection does not keep it alive.
     */
    private readonly string $windowKey;

    /**
     * @param  Closure(): Redis  $rawConnector  builds the raw client
     */
    public function __construct($client, callable $connector, array $config, private readonly Closure $rawConnector)
    {
        parent::__construct($client, $connector, $config);

        $this->windowKey = 'spawn.redis.raw-window.'.spl_object_id($this);
        $this->raw = ($this->rawConnector)();
    }

    /**
     * Run the callback with values sent and read as they are, in this coroutine and nowhere
     * else.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public function withoutSerializationOrCompression(callable $callback)
    {
        if (! $this->serialized() && ! $this->compressed()) {
            return $callback();
        }

        $context = coroutine_context();
        $previous = $context->findLocal($this->windowKey);

        $context->set($this->windowKey, true, true);
        $this->openWindows++;

        try {
            return $callback();
        } finally {
            $this->openWindows--;
            $context->set($this->windowKey, $previous, true);
        }
    }

    /**
     * Close the raw pool with the configured one, so that a purged connection leaves no idle
     * sockets behind.
     */
    public function disconnect()
    {
        parent::disconnect();

        try {
            $this->raw->close();
        } catch (Throwable) {
            //
        }
    }

    /**
     * Whether the pool replaces a dead link that a coroutine still holds. It does from the
     * fork's 0.8.2; before that the link stayed with the coroutine and every later command of
     * it failed with "Connection closed", so only a new client got past a lost connection.
     * 0.8.3 is the first release that says which one it is.
     */
    private static function poolReplacesDeadLinks(): bool
    {
        return defined('Redis::TRUEASYNC_VERSION')
            && version_compare(\Redis::TRUEASYNC_VERSION, '0.8.3', '>=');
    }

    /**
     * Whether the error Laravel looked at last was a lost connection. Laravel asks
     * causedByLostConnection() and then calls rebuildClient() with nothing in between that
     * could suspend, so the answer still belongs to the calling coroutine when it is read.
     */
    private bool $lastErrorLostConnection = false;

    protected function causedByLostConnection(Throwable $e)
    {
        // phpredis wraps the cancellation of a coroutine that is reading a reply. A retry would run
        // the command again for a request that has been called off, and lose the cancellation.
        $lost = ! self::isCancellation($e) && parent::causedByLostConnection($e);

        // READONLY comes over a live link to a primary turned replica: the pool would hand the
        // same link back, so only a new client, resolving the host again, gets past it. So does
        // one whose reply was cut short, in a phpredis that keeps the link.
        $this->lastErrorLostConnection = $lost && ! str_contains($e->getMessage(), 'READONLY')
            && ! self::leftReplyUnread($e);

        return $lost;
    }

    /** Whether the coroutine was cancelled, by the server for a client that hung up or by anyone else. */
    private static function isCancellation(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof \Cancellation) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the link went back to the pool with a reply still to come, which the next request to
     * take it would read as the answer to its own command. The fork does so up to 0.8.4 when EVAL, a
     * raw command or a SCAN is cancelled or times out; every other read closes the link.
     */
    private static function leftReplyUnread(Throwable $e): bool
    {
        return str_contains($e->getMessage(), 'socket error on read socket')
            && (! defined('Redis::TRUEASYNC_VERSION') || version_compare(\Redis::TRUEASYNC_VERSION, '0.8.4', '<='));
    }

    /**
     * Laravel's, and a new client when a cancelled command left its reply unread: Laravel rebuilds
     * one for a lost connection, which a cancellation is not.
     */
    public function command($method, array $parameters = [])
    {
        try {
            return parent::command($method, $parameters);
        } catch (RedisException $e) {
            if (self::isCancellation($e) && self::leftReplyUnread($e)) {
                $this->rebuildClient();
            }

            throw $e;
        }
    }

    public function scan($cursor, $options = [])
    {
        return $this->scanning(fn () => parent::scan($cursor, $options));
    }

    public function sscan($key, $cursor, $options = [])
    {
        return $this->scanning(fn () => parent::sscan($key, $cursor, $options));
    }

    public function hscan($key, $cursor, $options = [])
    {
        return $this->scanning(fn () => parent::hscan($key, $cursor, $options));
    }

    public function zscan($key, $cursor, $options = [])
    {
        return $this->scanning(fn () => parent::zscan($key, $cursor, $options));
    }

    /** Laravel sends the scans past command(), and handles no error of theirs. */
    private function scanning(Closure $scan): mixed
    {
        try {
            return $scan();
        } catch (RedisException $e) {
            if (self::leftReplyUnread($e)) {
                $this->lastErrorLostConnection = false;
                $this->rebuildClient();
            }

            throw $e;
        }
    }

    /**
     * A lost connection is the pool's to heal: the link that died was this coroutine's alone,
     * and the pool replaces it on the coroutine's next command — Laravel's retry, for the
     * commands it retries. A new client would build a new pool for the whole worker, and every
     * coroutine that met the same outage would build one more. Other errors that make Laravel
     * rebuild — READONLY after a failover, a command or a pipelined transaction that left replies
     * unread — and a pool too old to replace a dead link rebuild as before. Inside a window that
     * rebuild is the raw client's: that one is replaced, and the configured client, which
     * every other coroutine is using, is left as it is.
     */
    protected function rebuildClient()
    {
        $client = $this->client;

        if ($this->lastErrorLostConnection && self::poolReplacesDeadLinks()
            && method_exists($client, 'getPool') && $client->getPool() !== null) {
            $this->lastErrorLostConnection = false;

            return;
        }

        $this->lastErrorLostConnection = false;

        if ($this->client !== $this->raw) {
            parent::rebuildClient();

            return;
        }

        try {
            $this->raw->close();
        } catch (Throwable) {
            //
        }

        $this->raw = ($this->rawConnector)();
    }
}
