<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;
use Illuminate\Support\ConfigurationUrlParser;
use Spawn\Laravel\Config\AsyncConfig;
use Spawn\Laravel\Foundation\AsyncApplication;
use WeakMap;

use function Illuminate\Support\enum_value;

/**
 * Gives a request that rewrote the settings of a connection a connection of its own.
 *
 * Laravel keeps one Connection per name for the worker. `config()` inside a request is that request's alone,
 * so a switch to a tenant's database — write the settings, DB::purge(), use the connection — would close the
 * connection every other request is using and replace it with this tenant's.
 *
 * Here the first use of a name in a request decides, as the first use does in a process of php-fpm: with the
 * settings the worker's connection was made from, the request uses that one and its pool; with other settings
 * it gets one of its own, kept in its context and closed with it. purge() inside a request forgets that
 * decision, so the next use reads the settings again, and leaves the worker's connection to the others.
 *
 * A connection of a request's own opens a link of its own, as under php-fpm. A service shared by the worker
 * that takes such a connection into a property keeps it, and works on this request's database afterwards.
 *
 * Outside a request, and for the names of DB::build() and DB::connectUsing(), everything is Laravel's.
 */
class AsyncDatabaseManager extends DatabaseManager
{
    /** Key of RequestConnections in the request's context. */
    private readonly object $requestKey;

    /** @var array<string, array<string, mixed>|null> by name, the settings the worker's connection was made from */
    private array $sharedSettings = [];

    /** @var WeakMap<Connection, array<string, mixed>> the settings a request's own connection was made from */
    private WeakMap $ownSettings;

    /** The settings the next connection is made from, instead of the current request's: see make(). */
    private ?array $settings = null;

    public function __construct($app, ConnectionFactory $factory)
    {
        parent::__construct($app, $factory);

        $this->requestKey = new \stdClass();
        $this->ownSettings = new WeakMap();
        $this->reconnector = $this->restore(...);
    }

    public function connection($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $request = $this->request();

        if ($request === null) {
            return $this->sharedConnection($name, null);
        }

        $chosen = $request->chosen[$name] ??= $this->usesShared($name) ? true : $this->ownConnection($name, $request);

        return $chosen === true ? $this->sharedConnection($name, $this->settingsOfShared($name)) : $chosen;
    }

    public function purge($name = null)
    {
        $name = enum_value($name) ?: $this->getDefaultConnection();
        $request = $this->request();

        if ($request === null || $this->isUnconfigured($name)) {
            unset($this->sharedSettings[$name]);
            parent::purge($name);

            return;
        }

        $chosen = $request->chosen[$name] ?? true;
        unset($request->chosen[$name]);

        if ($chosen !== true) {
            $chosen->disconnect();
        } elseif (($this->connections[$name] ?? null)?->transactionLevel() > 0) {
            $this->connections[$name]->rollBack(0);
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

        if ($request === null || $this->isUnconfigured($name)) {
            return parent::reconnect($name);
        }

        $chosen = $request->chosen[$name] ?? null;

        if ($chosen !== null && $this->currentSettings($name) !== ($chosen === true
            ? $this->settingsOfShared($name)
            : $this->ownSettings[$chosen])) {
            $this->purge($name);

            return $this->connection($name);
        }

        $isNew = $chosen === null && ! ($this->usesShared($name) && isset($this->connections[$name]));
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
        $name = $connection->getNameWithReadWriteType();
        $settings = $this->ownSettings[$connection] ?? null;

        if ($settings !== null) {
            $this->refresh($connection, $name, self::forOneRequest($settings, $this->factory));

            return;
        }

        if ($this->request() === null) {
            $connection->setPdo(parent::reconnect($name)->getRawPdo());

            return;
        }

        // Another object than the one under the name now is a purged one somebody still holds.
        $current = $this->connections[$name] ?? null;

        if ($current !== null) {
            $this->refresh($current, $name, $this->settingsOfShared($name));
        } else {
            $current = $this->sharedConnection($name, $this->settingsOfShared($name));
        }

        if ($current !== $connection) {
            $connection->setPdo($current->getRawPdo());
        }
    }

    /**
     * @param  array<string, mixed>|null  $settings  see make()
     */
    private function refresh(Connection $connection, string $name, ?array $settings): void
    {
        $connection->disconnect();

        $fresh = $this->make($name, $settings);

        $connection->setPdo($fresh->getRawPdo())
            ->setReadPdo($fresh->getRawReadPdo())
            ->setDirectPdo($fresh->getRawDirectPdo());

        $this->dispatchConnectionEstablishedEvent($connection);
    }

    /**
     * @param  array<string, mixed>|null  $settings  what to make it from when there is none yet, null for the current ones
     */
    private function sharedConnection(string $name, ?array $settings): Connection
    {
        if (isset($this->connections[$name])) {
            return $this->connections[$name];
        }

        $this->sharedSettings[$name] = $settings ?? $this->currentSettings($name);
        $this->connections[$name] = $connection = $this->make($name, $settings);
        $this->dispatchConnectionEstablishedEvent($connection);

        return $connection;
    }

    private function ownConnection(string $name, RequestConnections $request): Connection
    {
        $settings = $this->currentSettings($name);
        $connection = $this->make($name, $settings === null ? null : self::forOneRequest($settings, $this->factory));

        // Making a "::read" connection connects, which suspends: a sibling coroutine may have made one meanwhile.
        if (($request->chosen[$name] ?? null) instanceof Connection) {
            $connection->disconnect();

            return $request->chosen[$name];
        }

        $this->ownSettings[$connection] = $settings;
        $request->chosen[$name] = $connection;
        $this->dispatchConnectionEstablishedEvent($connection);

        return $connection;
    }

    /**
     * @param  array<string, mixed>|null  $settings  null for the current ones, or an exception when there are none
     */
    private function make(string $name, ?array $settings): Connection
    {
        [$database, $type] = $this->parseConnectionName($name);

        // Read by configuration() before anything in makeConnection() can suspend.
        $this->settings = $settings;

        return $this->configure($this->makeConnection($database), $type);
    }

    protected function configuration($name)
    {
        $settings = $this->settings;
        $this->settings = null;

        return $settings === null
            ? parent::configuration($name)
            : (new ConfigurationUrlParser())->parseConfiguration($settings);
    }

    /** What the current request keeps, or null outside one and under a configuration that is not per request. */
    private function request(): ?RequestConnections
    {
        $context = $this->app instanceof AsyncApplication ? $this->app->servedRequest() : null;

        if ($context === null) {
            return null;
        }

        $request = $context->find($this->requestKey);

        if ($request === null && $this->app['config'] instanceof AsyncConfig) {
            $context->set($this->requestKey, $request = new RequestConnections());
        }

        return $request;
    }

    /** Whether the worker's connection is made from the settings this request sees. */
    private function usesShared(string $name): bool
    {
        $current = $this->currentSettings($name);

        return $current === $this->configuredSettings($name)
            || $current === ($this->sharedSettings[$name] ?? null)
            || $this->isUnconfigured($name);
    }

    /** Whether the name stands in no configuration: one of DB::build() or DB::connectUsing(), or a mistake. */
    private function isUnconfigured(string $name): bool
    {
        return isset($this->dynamicConnectionConfigurations[$this->parseConnectionName($name)[0]])
            || ($this->currentSettings($name) === null && $this->configuredSettings($name) === null);
    }

    /** @return array<string, mixed>|null */
    private function settingsOfShared(string $name): ?array
    {
        return $this->sharedSettings[$name] ?? $this->configuredSettings($name);
    }

    /** @return array<string, mixed>|null */
    private function currentSettings(string $name): ?array
    {
        return Arr::get($this->app['config']['database.connections'], $this->parseConnectionName($name)[0]);
    }

    /** @return array<string, mixed>|null */
    private function configuredSettings(string $name): ?array
    {
        return Arr::get($this->app['config']->configured('database.connections'), $this->parseConnectionName($name)[0]);
    }

    /**
     * The settings with the pool cut down to what one request needs: no link before it is asked for, no health
     * check, and the session statements of these settings after those start-up took from the configured ones.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function forOneRequest(array $settings, ConnectionFactory $factory): array
    {
        $options = $settings['options'] ?? [];

        if (! defined('PDO::ATTR_POOL_ENABLED') || empty($options[constant('PDO::ATTR_POOL_ENABLED')])) {
            return $settings;
        }

        $pool = [
            constant('PDO::ATTR_POOL_MIN') => 0,
            constant('PDO::ATTR_POOL_HEALTHCHECK_INTERVAL') => 0,
        ];

        $initSql = PoolAttributes::initSql();

        if ($initSql !== null) {
            $statements = PoolInitSql::forConnection($factory, $settings);
            $present = (array) ($options[$initSql] ?? []);

            if ($statements !== [] && array_slice($present, -count($statements)) !== $statements) {
                $pool[$initSql] = [...$present, ...$statements];
            }
        }

        return PoolAttributes::addTo($settings, $pool);
    }
}
