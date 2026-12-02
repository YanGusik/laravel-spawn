<?php

namespace Spawn\Laravel\Database;

/**
 * The statement a recorded prepare() hands back: executing it runs nothing.
 *
 * @internal
 */
final class PoolInitSqlStatement extends \PDOStatement
{
    public function execute(?array $params = null): bool
    {
        return true;
    }
}
