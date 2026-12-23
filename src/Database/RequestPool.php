<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Connectors\ConnectionFactory;

/**
 * Puts a request's own connection behind the PDO pool, so that each coroutine of the request has a link of its own.
 *
 * The pool is cut down to what one request needs: no link before it is asked for and no health check. Settings
 * written from scratch, as those of DB::build() and DB::connectUsing() are, get the worker's pool options first.
 *
 * @internal
 */
final readonly class RequestPool
{
    /**
     * @param  array<string, mixed>  $workerPool  the `async.db_pool` section of the configuration
     */
    public function __construct(private ConnectionFactory $factory, private array $workerPool)
    {
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>  unchanged when the pool is off, or is not for this connection
     */
    public function addTo(array $settings): array
    {
        if (! defined('PDO::ATTR_POOL_ENABLED')) {
            return $settings;
        }

        $enabled = constant('PDO::ATTR_POOL_ENABLED');
        $chosen = $settings['options'][$enabled] ?? null;

        if ($chosen === null && ! empty($this->workerPool['enabled']) && PoolAttributes::canTake($settings)) {
            $settings = PoolAttributes::addTo($settings, PoolAttributes::forPool($this->workerPool));
        } elseif (empty($chosen)) {
            return $settings;
        } elseif (PoolAttributes::isPrivateMemory($settings)) {
            // Start-up gave the options to the database file the request put this one in place of.
            return PoolAttributes::addTo($settings, [$enabled => false]);
        }

        return PoolAttributes::addTo($settings, [
            constant('PDO::ATTR_POOL_MIN') => 0,
            constant('PDO::ATTR_POOL_HEALTHCHECK_INTERVAL') => 0,
        ] + $this->sessionStatements($settings));
    }

    /**
     * The session statements of these settings, after those start-up took from the configured ones.
     *
     * @param  array<string, mixed>  $settings
     * @return array<int, list<string>>
     */
    private function sessionStatements(array $settings): array
    {
        $attribute = PoolAttributes::initSql();

        if ($attribute === null) {
            return [];
        }

        $statements = PoolInitSql::forConnection($this->factory, $settings);
        $present = (array) ($settings['options'][$attribute] ?? []);

        if ($statements === [] || array_slice($present, -count($statements)) === $statements) {
            return [];
        }

        return [$attribute => [...$present, ...$statements]];
    }
}
