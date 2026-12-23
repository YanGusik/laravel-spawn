<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\ConnectionInterface;

/**
 * What one request has settled about the connections of a shared service: see ServiceConnections.
 *
 * @internal
 */
final class ServiceConnectionsState
{
    /** @var array<string, ConnectionInterface> by role, those the request put into the service */
    public array $replaced = [];

    public function __construct(public readonly string $default)
    {
    }
}
