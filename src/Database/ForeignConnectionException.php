<?php

namespace Spawn\Laravel\Database;

use LogicException;

/**
 * A database connection one request made for itself was used outside that request: see AsyncDatabaseManager.
 */
final class ForeignConnectionException extends LogicException
{
    public function __construct(public readonly string $connectionName)
    {
        parent::__construct(
            "Database connection [{$connectionName}] was made inside another request and answers only that one. "
            .'Something that outlives the request, such as a singleton first built in it, keeps the connection. Register '
            .'that service with scoped(), or let it ask for the connection by name at each use, or register the '
            ."connection for every request: in config/database.php, or with DB::connectUsing() in a provider's boot()."
        );
    }
}
