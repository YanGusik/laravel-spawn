<?php

namespace Spawn\Laravel\Queue;

use Illuminate\Queue\DatabaseQueue;
use Spawn\Laravel\Database\ServiceConnections;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * Laravel's database queue, one object for the worker, on the connection its name stands for in the current
 * request: see ServiceConnections. The class is the same otherwise.
 */
final class AsyncDatabaseQueue extends DatabaseQueue
{
    /** Null while the parent's constructor assigns the connection, which this holds already. */
    private ?ServiceConnections $connections = null;

    protected $database {
        get => $this->connections->get('jobs');
        set {
            $this->connections?->set('jobs', $value);
        }
    }

    /**
     * @param  array<string, mixed>  $config  the queue's configuration, whose connection name DatabaseConnector reads
     */
    public static function from(DatabaseQueue $queue, AsyncApplication $app, array $config): self
    {
        $async = new self(
            $queue->database,
            $queue->table,
            $queue->default,
            $queue->retryAfter,
            $queue->dispatchAfterCommit,
        );

        $async->connections = new ServiceConnections(
            $app,
            ['jobs' => $config['connection'] ?? null],
            ['jobs' => $queue->database],
        );

        return $async;
    }
}
