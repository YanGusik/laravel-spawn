<?php

namespace Spawn\Laravel\Queue;

use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\DatabaseQueue;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * Answers with AsyncDatabaseQueue where the connector it stands in for makes Laravel's own DatabaseQueue. A queue
 * of any other class, as an application's own connector makes, is left as it is.
 */
final readonly class AsyncDatabaseConnector implements ConnectorInterface
{
    public function __construct(private ConnectorInterface $connector, private AsyncApplication $app)
    {
    }

    public function connect(array $config)
    {
        $queue = $this->connector->connect($config);

        return $queue::class === DatabaseQueue::class ? AsyncDatabaseQueue::from($queue, $this->app, $config) : $queue;
    }
}
