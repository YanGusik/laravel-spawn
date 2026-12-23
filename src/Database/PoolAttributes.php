<?php

namespace Spawn\Laravel\Database;

use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use RuntimeException;

/**
 * The PDO attributes that put a connection behind the TrueAsync connection pool.
 *
 * They are constants of PDO in the TrueAsync build of PHP and in no other, so they are read by
 * name rather than written as `PDO::ATTR_POOL_ENABLED`: a build without the pool then reports
 * which attribute it is missing instead of dying on an undefined constant, and static analysis,
 * which reads the stock PDO, stops guessing about a class it cannot see the whole of.
 */
final class PoolAttributes
{
    /** The drivers of Laravel whose PDO driver has a pool. */
    private const POOLED_DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlite'];

    /**
     * The options a pooled connection is configured with.
     *
     * @param  array<string, mixed>  $pool  The `async.db_pool` section of the configuration.
     * @return array<int, mixed>  Keyed by PDO attribute, ready to merge into a connection's options.
     *
     * @throws RuntimeException When this PHP build has no connection pool.
     */
    public static function forPool(array $pool): array
    {
        return [
            self::attribute('ATTR_POOL_ENABLED') => true,
            self::attribute('ATTR_POOL_MIN') => $pool['min'] ?? 2,
            self::attribute('ATTR_POOL_MAX') => $pool['max'] ?? 10,
            // The attribute is in milliseconds, the config in seconds.
            self::attribute('ATTR_POOL_HEALTHCHECK_INTERVAL') => (int) (($pool['healthcheck_interval'] ?? 30) * 1000),
        ];
    }

    /**
     * The attribute that carries a connection's session statements to every pooled connection,
     * or null on a build without it (before TrueAsync 1.0.0).
     */
    public static function initSql(): ?int
    {
        return defined('PDO::ATTR_POOL_INIT_SQL') ? constant('PDO::ATTR_POOL_INIT_SQL') : null;
    }

    /**
     * The connection's options with the pool's added, and those of each read, write and direct entry that
     * names options of its own: Laravel merges such an entry over the connection with array_merge(), so its
     * options replace the connection's. An entry is a map, or a list Laravel picks one of at random.
     *
     * @param  array<string, mixed>  $connection
     * @param  array<int, mixed>  $poolOptions
     * @return array<string, mixed>
     */
    public static function addTo(array $connection, array $poolOptions): array
    {
        $connection['options'] = array_replace($connection['options'] ?? [], $poolOptions);

        foreach (['read', 'write', 'direct'] as $type) {
            if (! is_array($connection[$type] ?? null)) {
                continue;
            }

            $entries = isset($connection[$type][0]) ? $connection[$type] : [$connection[$type]];

            foreach ($entries as $index => $entry) {
                if (is_array($entry) && array_key_exists('options', $entry)) {
                    $entries[$index]['options'] = array_replace((array) $entry['options'], $poolOptions);
                }
            }

            $connection[$type] = isset($connection[$type][0]) ? $entries : $entries[0];
        }

        return $connection;
    }

    /**
     * Whether the pool takes a connection with these settings. One it does not take fails on its first query with
     * the pool's options and works without them, on a single link.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function canTake(array $connection): bool
    {
        $connection = (new ConfigurationUrlParser())->parseConfiguration($connection);

        return in_array($connection['driver'] ?? null, self::POOLED_DRIVERS, true)
            && ! self::isPrivateMemory($connection)
            && empty($connection['options'][PDO::ATTR_PERSISTENT]);
    }

    /**
     * Whether this is an in-memory SQLite database only the link that opened it can see.
     *
     * @param  array<string, mixed>  $connection
     */
    public static function isPrivateMemory(array $connection): bool
    {
        $connection = (new ConfigurationUrlParser())->parseConfiguration($connection);
        $database = (string) ($connection['database'] ?? '');

        return ($connection['driver'] ?? null) === 'sqlite'
            && ($database === '' || str_contains($database, ':memory:') || str_contains($database, 'mode=memory'))
            && ! str_contains($database, 'cache=shared');
    }

    private static function attribute(string $name): int
    {
        if (! defined("PDO::$name")) {
            throw new RuntimeException(
                "This PHP build has no PDO connection pool: PDO::$name is not defined. "
                .'Serve on the TrueAsync build, or switch the pool off with async.db_pool.enabled.'
            );
        }

        return constant("PDO::$name");
    }
}
