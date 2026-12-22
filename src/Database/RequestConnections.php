<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Connection;
use Throwable;

/**
 * Which connection each name stands for in one request: see AsyncDatabaseManager. It lives in the request's
 * context and closes the request's own connections when that context goes.
 *
 * @internal
 */
final class RequestConnections
{
    /** @var array<string, Connection|true> by name: a connection of the request's own, or true for the worker's */
    public array $chosen = [];

    /** @return array<string, Connection> the request's own */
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
        foreach ($this->own() as $name => $connection) {
            try {
                $connection->disconnect();
            } catch (Throwable $e) {
                error_log("[async] closing the request's connection '{$name}' failed: ".$e->getMessage());
            }
        }
    }
}
