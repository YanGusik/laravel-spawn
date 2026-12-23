<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Connection;
use Throwable;
use WeakMap;

/**
 * What one request has done with the database manager: which connection each name stands for, and what the request
 * registered itself. See AsyncDatabaseManager. It lives in the request's context and closes the request's own
 * connections when that context goes, which is when the last coroutine of the request ends.
 *
 * @internal
 */
final class RequestConnections
{
    /** @var array<string, Connection|true> by name: a connection of the request's own, or true for the worker's */
    public array $chosen = [];

    /** @var array<string, array<string, mixed>> by name, what DB::build() was given */
    public array $configurations = [];

    /** @var array<string, callable|false> by connection name or driver: DB::extend(), or false after DB::forgetExtension() */
    public array $extensions = [];

    /** @var WeakMap<Connection, string> every connection made for the request, and its name; purged ones may reconnect */
    public readonly WeakMap $made;

    public function __construct()
    {
        $this->made = new WeakMap();
    }

    /** @return array<string, Connection> the request's own, by name */
    public function own(): array
    {
        return array_filter($this->chosen, is_object(...));
    }

    /**
     * A connection and its grammar refer to each other, so without this one its sockets would stay open until
     * the garbage collector ran.
     */
    public function __destruct()
    {
        foreach ($this->made as $connection => $name) {
            try {
                $connection->disconnect();
            } catch (Throwable $e) {
                error_log("[async] closing the request's connection '{$name}' failed: ".$e->getMessage());
            }
        }
    }
}
