<?php

namespace Spawn\Laravel\Cache;

use Illuminate\Cache\DatabaseStore;
use Spawn\Laravel\Database\ServiceConnections;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * Laravel's database cache store, one object for the worker, on the connections its names stand for in the
 * current request: see ServiceConnections. The class is the same otherwise.
 */
final class AsyncDatabaseStore extends DatabaseStore
{
    /** Null while the parent's constructor assigns the connections, which this holds already. */
    private ?ServiceConnections $connections = null;

    protected $connection {
        get => $this->connections->get('data');
        set {
            $this->connections?->set('data', $value);
        }
    }

    protected $lockConnection {
        get => $this->connections->get('locks');
        set {
            $this->connections?->set('locks', $value);
        }
    }

    /**
     * @param  array<string, mixed>  $config  the store's configuration, whose connection names CacheManager reads
     */
    public static function from(DatabaseStore $store, AsyncApplication $app, array $config): self
    {
        $connection = $config['connection'] ?? null;

        $async = new self(
            $store->connection,
            $store->table,
            $store->prefix,
            $store->lockTable,
            $store->lockLottery,
            $store->defaultLockTimeoutInSeconds,
            $store->serializableClasses,
        );

        $async->connections = new ServiceConnections(
            $app,
            ['data' => $connection, 'locks' => $config['lock_connection'] ?? $connection],
            ['data' => $store->connection, 'locks' => $store->lockConnection],
        );

        return $async;
    }
}
