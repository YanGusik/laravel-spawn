<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\ConnectionInterface;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * The database connections of a service the worker shares, where Laravel's own class keeps the Connection objects.
 *
 * Kept by the first request to use the service, a tenant's connection would serve every request after it. Here
 * the service keeps names, and each use inside a request asks what the name stands for there. A name left out of
 * the configuration means the default connection, taken when the request first uses the service, as when a process
 * of php-fpm builds it: a later change of the default leaves the service where it is. A connection a request puts
 * into the service itself, as DatabaseStore::setConnection() does, is that request's.
 *
 * Outside a request the service has the objects it was given, as in Laravel. One first built inside a request asks
 * for its own there, since those it was given may be that request's.
 */
final class ServiceConnections
{
    /** @var array<string, ConnectionInterface|null> by role, those used outside a request */
    private array $outside;

    /**
     * @param  array<string, \UnitEnum|string|null>  $names  by role in the service, null for the default connection
     * @param  array<string, ConnectionInterface|null>  $given  by role, what Laravel built the service with
     */
    public function __construct(
        private readonly AsyncApplication $app,
        private readonly array $names,
        array $given,
    ) {
        $this->outside = $app->servedRequest() === null ? $given : [];
    }

    public function get(string $role): ConnectionInterface
    {
        $request = $this->app->servedRequest();

        if ($request === null) {
            return $this->outside[$role] ??= $this->app->make('db')->connection($this->names[$role]);
        }

        $state = $request->findLocal($this);

        if ($state === null) {
            $request->set($this, $state = new ServiceConnectionsState($this->app->make('db')->getDefaultConnection()));
        }

        return $state->replaced[$role]
            ?? $this->app->make('db')->connection($this->names[$role] ?? $state->default);
    }

    /** @param  ConnectionInterface|null  $connection  null to go back to the name */
    public function set(string $role, ?ConnectionInterface $connection): void
    {
        $request = $this->app->servedRequest();

        if ($request === null) {
            $this->outside[$role] = $connection;

            return;
        }

        $this->get($role);
        $request->findLocal($this)->replaced[$role] = $connection;
    }
}
