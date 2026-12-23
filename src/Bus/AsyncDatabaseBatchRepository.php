<?php

namespace Spawn\Laravel\Bus;

use Illuminate\Bus\DatabaseBatchRepository;
use Spawn\Laravel\Database\ServiceConnections;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * Laravel's repository of job batches, one object for the worker, on the connection its name stands for in the
 * current request: see ServiceConnections. The class is the same otherwise.
 */
final class AsyncDatabaseBatchRepository extends DatabaseBatchRepository
{
    /** Null while the parent's constructor assigns the connection, which this holds already. */
    private ?ServiceConnections $connections = null;

    protected $connection {
        get => $this->connections->get('batches');
        set {
            $this->connections?->set('batches', $value);
        }
    }

    public static function from(DatabaseBatchRepository $repository, AsyncApplication $app): self
    {
        $async = new self($repository->factory, $repository->connection, $repository->table);

        $async->connections = new ServiceConnections(
            $app,
            ['batches' => $app->make('config')->get('queue.batching.database')],
            ['batches' => $repository->connection],
        );

        return $async;
    }
}
