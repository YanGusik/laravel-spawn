<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Connectors\SQLiteConnector;
use Throwable;

/**
 * The session statements Laravel runs on a new connection, for the pool to run on each of its own.
 *
 * Laravel's connectors configure a connection once, right after connecting: `SET NAMES`,
 * `time_zone`, `sql_mode` and the isolation level on MySQL, `search_path` and the like on
 * PostgreSQL, pragmas on SQLite. Behind the pool those statements reach the one slot that ran
 * them, and the reset of that slot wipes them again; every other slot runs without. The pool
 * runs `PDO::ATTR_POOL_INIT_SQL` on each physical connection it opens, and on MySQL again after
 * a reset, so the statements belong there.
 *
 * They are taken from the connector itself: its own configure methods run against a recorder
 * instead of a connection, so what the pool runs is what Laravel would have run, for the
 * connector the application resolves. A connector this class does not know is left alone.
 */
final class PoolInitSql
{
    /**
     * @param  array<string, mixed>  $config  one entry of `database.connections`
     * @return list<string>  empty when the connector configures nothing, or is not known
     */
    public static function forConnection(ConnectionFactory $factory, array $config): array
    {
        try {
            $connector = $factory->createConnector($config);
        } catch (Throwable) {
            return [];
        }

        $recorder = new PoolInitSqlRecorder($config['version'] ?? null);

        $configure = match (true) {
            $connector instanceof MySqlConnector => function () use ($recorder, $config): void {
                $this->configureConnection($recorder, $config);
            },
            $connector instanceof PostgresConnector => function () use ($recorder, $config): void {
                $this->configureIsolationLevel($recorder, $config);
                $this->configureTimezone($recorder, $config);
                $this->configureSearchPath($recorder, $config);
                $this->configureSynchronousCommit($recorder, $config);
            },
            $connector instanceof SQLiteConnector => function () use ($recorder, $config): void {
                $this->configurePragmas($recorder, $config);
                $this->configureForeignKeyConstraints($recorder, $config);
                $this->configureBusyTimeout($recorder, $config);
                $this->configureJournalMode($recorder, $config);
                $this->configureSynchronous($recorder, $config);
            },
            default => null,
        };

        if ($configure === null) {
            return [];
        }

        /* A connector the application extended may do more in its configure methods than the
         * recorder answers for; the connection then keeps Laravel's own behaviour. */
        try {
            \Closure::bind($configure, $connector, $connector::class)();
        } catch (Throwable $e) {
            error_log('[async] the session statements of '.$connector::class.' cannot be taken for the pool, '
                .'so they reach one pooled connection only: '.$e->getMessage());

            return [];
        }

        return $recorder->statements;
    }
}
