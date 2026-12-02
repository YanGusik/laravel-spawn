<?php

namespace Spawn\Laravel\Database;

use PDO;

/**
 * Stands in for the connection a connector configures, and keeps what it would have run.
 *
 * MySQL's connector takes a PDO by type, so this is one; it is never connected.
 *
 * @internal
 */
final class PoolInitSqlRecorder extends PDO
{
    /** @var list<string> */
    public array $statements = [];

    public function __construct(private readonly ?string $version)
    {
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;

        return 0;
    }

    public function prepare(string $query, array $options = []): PoolInitSqlStatement
    {
        $this->statements[] = $query;

        return new PoolInitSqlStatement();
    }

    public function getAttribute(int $attribute): mixed
    {
        /* Only strict MySQL asks, for the sql_mode of its version. Without a `version` in the
         * config 8.0.11's mode is taken, the one every MySQL since takes; asking the server would
         * hold up every worker's start on a host that may not even be in use. MySQL 5.7 needs
         * `'version' => '5.7'` for NO_AUTO_CREATE_USER. */
        return $attribute === PDO::ATTR_SERVER_VERSION ? ($this->version ?? '8.0.11') : null;
    }
}
