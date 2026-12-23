<?php

namespace Spawn\Laravel\Database;

use Async\Context;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use RuntimeException;
use Spawn\Laravel\Config\AsyncConfig;
use Spawn\Laravel\Foundation\AsyncApplication;
use WeakMap;

use function Illuminate\Support\enum_value;

/**
 * Keeps what a request does to the database connections its own.
 *
 * Laravel keeps one Connection per name for the worker. `config()` inside a request is that request's alone,
 * so a switch to a tenant's database — write the settings, DB::purge(), use the connection — would close the
 * connection every other request is using and replace it with this tenant's.
 *
 * Here the first use of a name in a request decides, as the first use does in a process of php-fpm: with the
 * settings the worker's connection was made from, the request uses that one and its pool; with other settings
 * it gets one of its own. A name that is not configured decides nothing. purge() inside a request forgets the
 * decision, so the next use reads the settings again, and leaves the worker's connection to the others.
 *
 * DB::connectUsing(), build(), extend() and forgetExtension() inside a request are that request's too: every
 * coroutine of it sees them, and to any other request the name means the configured connection, or none. Called
 * at boot they are the worker's, and start-up puts those connections behind the pool: see poolRegistered().
 *
 * A connection of a request's own:
 * - is kept in the request's context and closed with it, once its last coroutine has ended;
 * - opens links of its own, as under php-fpm, from a pool that starts empty;
 * - comes back after a lost link from the settings it was made with;
 * - answers that request alone, and throws a ForeignConnectionException anywhere else. A service shared by the
 *   worker must not keep one; Laravel's own that do ask by name instead: see ServiceConnections.
 *
 * Outside a request everything is Laravel's.
 */
class AsyncDatabaseManager extends DatabaseManager
{
    /** Key of RequestConnections in the request's context. */
    private readonly object $requestKey;

    /** @var array<string, array<string, mixed>> by name, the settings the worker's connection was made from */
    private array $sharedSettings = [];

    /** @var array<string, array<string, mixed>> by name, what connectUsing() and build() were given outside a request */
    private array $registered = [];

    /** Whether start-up has reached the connections: from then on a registered one is made again from its settings. */
    private bool $started = false;

    /** @var WeakMap<Connection, OwnConnection> what each request's own connection was made from */
    private WeakMap $own;

    public function __construct($app, ConnectionFactory $factory)
    {
        parent::__construct($app, $factory);

        $this->requestKey = new \stdClass();
        $this->own = new WeakMap();
        $this->reconnector = $this->restore(...);
    }

    /**
     * Take over what providers registered on Laravel's manager before this one replaced it.
     */
    public function adopt(DatabaseManager $stock): static
    {
        $this->extensions = $stock->extensions;
        $this->dynamicConnectionConfigurations = $stock->dynamicConnectionConfigurations;

        foreach ($stock->connections as $name => $connection) {
            $this->connections[$name] = $connection->setReconnector($this->reconnector);

            if (isset($this->dynamicConnectionConfigurations[$name])) {
                $this->registered[$name] = $this->dynamicConnectionConfigurations[$name];
            } elseif ($this->inConfig($name) === null) {
                // One of connectUsing(): the connection alone still has its settings.
                $this->registered[$name] = $connection->getConfig();
            }
        }

        return $this;
    }

    /**
     * Put the connections boot registered with connectUsing() and build() behind the pool, as start-up does with
     * the configured ones: each is closed, and the first use makes it again from the settings it was registered
     * with. One the pool cannot take stays as boot left it, on a single link.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $pooled  the settings with the pool's options
     * @return array<string, bool>  by name, every connection boot registered, and whether it is behind the pool now
     */
    public function poolRegistered(Closure $pooled): array
    {
        $result = [];
        $this->started = true;

        foreach ($this->dynamicConnectionConfigurations as $name => $settings) {
            if (PoolAttributes::canTake($settings)) {
                $this->dynamicConnectionConfigurations[$name] = $pooled($settings);
            }
        }

        foreach ($this->registered as $name => $settings) {
            if ($result[$name] = PoolAttributes::canTake($settings)) {
                parent::purge($name);
                $this->registered[$name] = $pooled($settings);
            }
        }

        return $result;
    }

    public function connection($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $request = $this->request();

        if ($request === null) {
            return $this->connections[$name] ?? $this->openShared($name, $this->settingsOutsideRequest($name));
        }

        $chosen = $request->chosen[$name] ?? null;

        if ($chosen instanceof Connection) {
            return $chosen;
        }

        if ($chosen === null && ! $this->usesShared($name, $request)) {
            return $this->openOwn($name, $request);
        }

        // Never from the request's settings: what is made here answers the whole worker.
        $shared = $this->connections[$name] ?? $this->openShared($name, $this->settingsOfShared($name));
        $request->chosen[$name] = true;

        return $shared;
    }

    public function build(array $config)
    {
        $request = $this->request();

        if ($request === null) {
            return parent::build($config);
        }

        $config['name'] ??= static::calculateDynamicConnectionName($config);
        $request->configurations[$config['name']] = $config;

        return $this->connectUsing($config['name'], $config, true);
    }

    /**
     * @throws RuntimeException without $force, when the current request already uses the name or boot registered it
     */
    public function connectUsing(\UnitEnum|string $name, array $config, bool $force = false)
    {
        $name = enum_value($name);
        $context = $this->context();
        $request = $this->request();

        // Laravel does not read a URL here, as it does in the settings of a connection it makes again.
        $settings = isset($config['url']) ? Arr::except($config, 'url') : $config;

        if ($request === null) {
            $connection = parent::connectUsing($name, $config, $force);
            $this->registered[$name] = $settings;

            return $connection;
        }

        if ($force) {
            $this->purge($name);
        }

        if (isset($request->chosen[$name]) || (! $force && isset($this->registered[$name]))) {
            throw new RuntimeException("Cannot establish connection [$name] because another connection with that name already exists.");
        }

        $own = new OwnConnection($name, $settings, null, new ConnectionOwner($context, $name));

        return $this->keep($this->makeOwn($own), $own, $request);
    }

    public function extend($name, callable $resolver)
    {
        $request = $this->request();

        if ($request === null) {
            parent::extend($name, $resolver);
        } else {
            $request->extensions[$name] = $resolver;
        }
    }

    public function forgetExtension($name)
    {
        $request = $this->request();

        if ($request === null) {
            parent::forgetExtension($name);
        } elseif (isset($this->extensions[$name])) {
            $request->extensions[$name] = false;
        } else {
            unset($request->extensions[$name]);
        }
    }

    /**
     * Inside a request: close the request's own connection of this name, or roll back what this coroutine has open
     * on the worker's, and decide anew at the next use. The worker's connection stays open.
     */
    public function purge($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $request = $this->request();

        if ($request === null) {
            unset($this->sharedSettings[$name], $this->registered[$name]);
            parent::purge($name);

            return;
        }

        $chosen = $request->chosen[$name] ?? true;
        unset($request->chosen[$name]);

        if ($chosen === true) {
            $chosen = $this->connections[$name] ?? null;
        }

        if ($chosen === null) {
            return;
        }

        if (isset($this->own[$chosen])) {
            $chosen->disconnect();
        } elseif ($chosen->transactionLevel() > 0) {
            $chosen->rollBack(0);
        }
    }

    public function disconnect($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $chosen = $this->request()?->chosen[$name] ?? true;

        $chosen === true ? parent::disconnect($name) : $chosen->disconnect();
    }

    public function reconnect($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $request = $this->request();

        if ($request === null) {
            return parent::reconnect($name);
        }

        $chosen = $request->chosen[$name] ?? null;

        if ($chosen !== null && $this->isOutdated($name, $chosen, $request)) {
            $this->purge($name);

            return $this->connection($name);
        }

        $isNew = $chosen === null && ! ($this->usesShared($name, $request) && isset($this->connections[$name]));
        $connection = $this->connection($name);

        if (! $isNew) {
            $this->restore($connection);
        }

        return $connection;
    }

    /** The worker's connections, with the current request's own in place of those they stand for. */
    public function getConnections()
    {
        return array_replace($this->connections, $this->request()?->own() ?? []);
    }

    /**
     * Give a connection new links from the settings it was made from: what every connection made here calls when
     * its link is lost. The request it happens in may have other settings under the same name.
     */
    private function restore(Connection $connection): void
    {
        $own = $this->own[$connection] ?? null;

        if ($own !== null) {
            $own->owner->refuseOthers();
            $connection->disconnect();
            $this->replaceLinks($connection, $this->makeOwn($own));

            return;
        }

        // By the object first: the settings of connectUsing() may carry the name of the connection they were copied from.
        $name = (string) (array_search($connection, $this->connections, true) ?: $connection->getNameWithReadWriteType());

        if ($this->request() === null) {
            $connection->setPdo(parent::reconnect($name)->getRawPdo());

            return;
        }

        // Another object than the one under the name now is a purged one somebody still holds.
        $current = $this->connections[$name] ?? null;

        if ($current !== null) {
            $settings = $this->settingsOfShared($name);
            $current->disconnect();
            $this->replaceLinks($current, $this->make($name, $settings, $this->resolver($name, $settings, $this->extensions)));
        } else {
            $current = $this->openShared($name, $this->settingsOfShared($name));
        }

        if ($current !== $connection) {
            $connection->setPdo($current->getRawPdo());
        }
    }

    private function replaceLinks(Connection $connection, Connection $fresh): void
    {
        $connection->setPdo($fresh->getRawPdo())
            ->setReadPdo($fresh->getRawReadPdo())
            ->setDirectPdo($fresh->getRawDirectPdo());

        $this->dispatchConnectionEstablishedEvent($connection);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function openShared(string $name, array $settings): Connection
    {
        $connection = $this->make($name, $settings, $this->resolver($name, $settings, $this->extensions));

        $this->sharedSettings[$name] = $settings;
        $this->connections[$name] = $connection;
        $this->dispatchConnectionEstablishedEvent($connection);

        return $connection;
    }

    private function openOwn(string $name, RequestConnections $request): Connection
    {
        $settings = $this->settingsInRequest($name, $request) ?? throw $this->notConfigured($name);
        $resolver = $this->resolver($name, $settings, $request->extensions + $this->extensions);
        $own = new OwnConnection($name, $settings, $resolver, new ConnectionOwner($this->context(), $name));
        $connection = $this->makeOwn($own);

        // Making a "::read" connection connects, which suspends: a sibling coroutine may have made one meanwhile.
        if (($request->chosen[$name] ?? null) instanceof Connection) {
            $connection->disconnect();

            return $request->chosen[$name];
        }

        return $this->keep($connection, $own, $request);
    }

    private function keep(Connection $connection, OwnConnection $own, RequestConnections $request): Connection
    {
        $request->chosen[$own->name] = $connection;

        // A resolver may answer with a connection of the worker's, and that one stays the worker's.
        if (in_array($connection, $this->connections, true)) {
            return $connection;
        }

        $this->own[$connection] = $own;
        $request->made[$connection] = $own->name;
        $own->owner->guard($connection);
        $this->dispatchConnectionEstablishedEvent($connection);

        return $connection;
    }

    private function makeOwn(OwnConnection $own): Connection
    {
        $pool = new RequestPool($this->factory, $this->app['config']->configured('async.db_pool') ?? []);

        return $this->make($own->name, $pool->addTo($own->settings), $own->resolver);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function make(string $name, array $settings, ?callable $resolver): Connection
    {
        [$database, $type] = $this->parseConnectionName($name);
        $settings = self::parsed($settings);

        return $this->configure(
            $resolver === null ? $this->factory->make($settings, $database) : $resolver($settings, $database),
            $type,
        );
    }

    /**
     * The resolver Laravel would ask for the connection: that of its name, else that of its driver.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, callable|false>  $extensions
     */
    private function resolver(string $name, array $settings, array $extensions): ?callable
    {
        if ($extensions === []) {
            return null;
        }

        $resolver = ($extensions[$this->parseConnectionName($name)[0]] ?? false)
            ?: ($extensions[self::parsed($settings)['driver'] ?? ''] ?? false);

        return $resolver ?: null;
    }

    protected function configuration($name)
    {
        return $this->registeredSettings($name) ?? parent::configuration($name);
    }

    /** What the current request keeps, or null outside one and under a configuration that is not per request. */
    private function request(): ?RequestConnections
    {
        $context = $this->context();

        if ($context === null) {
            return null;
        }

        // Its own only: under async:dev the contexts above are the server's.
        $request = $context->findLocal($this->requestKey);

        if ($request === null && $this->app['config'] instanceof AsyncConfig) {
            $context->set($this->requestKey, $request = new RequestConnections());
        }

        return $request;
    }

    private function context(): ?Context
    {
        return $this->app instanceof AsyncApplication ? $this->app->servedRequest() : null;
    }

    /**
     * What connectUsing() or build() were given for the name, in a worker. Elsewhere, as in Laravel, a connection of
     * connectUsing() cannot be made again.
     *
     * @return array<string, mixed>|null
     */
    private function registeredSettings(string $name): ?array
    {
        $isWorker = $this->started || ($this->app instanceof AsyncApplication && $this->app->isAsyncModeEnabled());

        return $isWorker ? $this->registered[$name] ?? null : null;
    }

    /** Whether the worker's connection is what this request would get from Laravel: it changed nothing about it. */
    private function usesShared(string $name, RequestConnections $request): bool
    {
        $settings = $this->settingsInRequest($name, $request);

        if ($request->extensions !== [] && $settings !== null
            && (isset($request->extensions[$this->parseConnectionName($name)[0]])
                || isset($request->extensions[self::parsed($settings)['driver'] ?? '']))) {
            return false;
        }

        return $settings === $this->configuredSettings($name)
            || ($settings !== null && $settings === ($this->sharedSettings[$name] ?? null));
    }

    /** Whether the request has changed what the connection it uses under this name would be made from. */
    private function isOutdated(string $name, Connection|true $chosen, RequestConnections $request): bool
    {
        if ($chosen === true) {
            return ! $this->usesShared($name, $request);
        }

        $own = $this->own[$chosen] ?? null;
        $settings = $this->settingsInRequest($name, $request);

        // Without settings under its name it is one of connectUsing(), and there is nothing to go by but its own.
        if ($own === null || $settings === null) {
            return false;
        }

        return $settings !== $own->settings
            || $own->resolver !== $this->resolver($name, $settings, $request->extensions + $this->extensions);
    }

    /**
     * The settings the worker's connection is made from, whatever the current request has under its name.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException when the worker has none
     */
    private function settingsOfShared(string $name): array
    {
        return $this->sharedSettings[$name]
            ?? $this->registered[$this->parseConnectionName($name)[0]]
            ?? $this->configuredSettings($name)
            ?? throw $this->notConfigured($name);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function settingsOutsideRequest(string $name): array
    {
        $database = $this->parseConnectionName($name)[0];

        return $this->registeredSettings($database)
            ?? $this->dynamicConnectionConfigurations[$database]
            ?? $this->inConfig($name)
            ?? throw $this->notConfigured($name);
    }

    /**
     * What Laravel would make the connection from now, in the current request.
     *
     * @return array<string, mixed>|null
     */
    private function settingsInRequest(string $name, RequestConnections $request): ?array
    {
        $database = $this->parseConnectionName($name)[0];

        return $request->configurations[$database]
            ?? $this->dynamicConnectionConfigurations[$database]
            ?? $this->inConfig($name);
    }

    /**
     * The same for a request that has changed nothing.
     *
     * @return array<string, mixed>|null
     */
    private function configuredSettings(string $name): ?array
    {
        $database = $this->parseConnectionName($name)[0];

        if (isset($this->dynamicConnectionConfigurations[$database])) {
            return $this->dynamicConnectionConfigurations[$database];
        }

        $config = $this->app['config'];

        return Arr::get(
            $config instanceof AsyncConfig ? $config->configured('database.connections') : $config['database.connections'],
            $database,
        );
    }

    /** @return array<string, mixed>|null */
    private function inConfig(string $name): ?array
    {
        return Arr::get($this->app['config']['database.connections'], $this->parseConnectionName($name)[0]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function parsed(array $settings): array
    {
        return (new ConfigurationUrlParser())->parseConfiguration($settings);
    }

    private function notConfigured(string $name): InvalidArgumentException
    {
        return new InvalidArgumentException("Database connection [{$this->parseConnectionName($name)[0]}] not configured.");
    }
}
