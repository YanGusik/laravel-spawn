<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\ConnectionInterface;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * The database connections of a service the worker shares, where Laravel's own class keeps the Connection objects.
 *
 * Kept by the first request to use the service, a tenant's connection would serve every request after it. Here
 * the service keeps names, and each use inside a request asks what the name stands for there.
 *
 * A name left out of the configuration means the default connection at the moment the service is built, as in
 * Laravel. For a service built outside a request, at boot as a rule, that is one name for the worker, and a request
 * that changes the default leaves the service on it. For one first built inside a request it is the default at each
 * request's first use, as when a process of php-fpm builds the service there.
 *
 * A connection put into the service itself, as DatabaseStore::setConnection() does, is that request's; put in
 * outside a request it is everybody's, under the name the worker has it by.
 *
 * Outside a request the service has the objects it was given, as in Laravel. One first built inside a request asks
 * for its own there, since those it was given may be that request's.
 */
final class ServiceConnections
{
    /** @var array<string, ConnectionInterface|null> by role, those used outside a request */
    private array $outside = [];

    /** @var array<string, ConnectionInterface> by role, those put in outside a request that the worker has no name for */
    private array $unnamed = [];

    /**
     * @param  array<string, \UnitEnum|string|null>  $names  by role in the service, null for the default connection
     * @param  array<string, ConnectionInterface|null>  $given  by role, what Laravel built the service with
     */
    public function __construct(
        private readonly AsyncApplication $app,
        private array $names,
        array $given,
    ) {
        if ($app->servedRequest() === null) {
            $default = $app->make('db')->getDefaultConnection();

            $this->names = array_map(static fn ($name) => $name ?? $default, $names);
            $this->outside = $given;
        }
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
            ?? $this->unnamed[$role]
            ?? $this->app->make('db')->connection($this->names[$role] ?? $state->default);
    }

    /** @param  ConnectionInterface|null  $connection  null to go back to the name */
    public function set(string $role, ?ConnectionInterface $connection): void
    {
        $request = $this->app->servedRequest();

        if ($request !== null) {
            $this->get($role);
            $request->findLocal($this)->replaced[$role] = $connection;

            return;
        }

        $this->outside[$role] = $connection;
        unset($this->unnamed[$role]);

        if ($connection === null) {
            return;
        }

        // By identity: the name in a connection's settings may be that of the one they were copied from.
        $name = array_search($connection, $this->app->make('db')->getConnections(), true);

        if ($name === false) {
            $this->unnamed[$role] = $connection;
        } else {
            $this->names[$role] = $name;
        }
    }

    /** What a clone of the service has: the same connections, and from now on its own. */
    public function copy(): self
    {
        $copy = clone $this;
        $request = $this->app->servedRequest();
        $state = $request?->findLocal($this);

        if ($state !== null) {
            $request->set($copy, clone $state);
        }

        return $copy;
    }
}
