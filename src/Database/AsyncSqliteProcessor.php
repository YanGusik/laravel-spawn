<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\SQLiteProcessor;

/**
 * Takes the id of an inserted row from the connection, which reads it in time, rather than from the pooled PDO:
 * see AsyncSqliteConnection::insert().
 */
class AsyncSqliteProcessor extends SQLiteProcessor
{
    public function processInsertGetId(Builder $query, $sql, $values, $sequence = null)
    {
        $connection = $query->getConnection();

        if (! $connection instanceof AsyncSqliteConnection) {
            return parent::processInsertGetId($query, $sql, $values, $sequence);
        }

        $connection->insert($sql, $values);

        $id = $connection->getLastInsertId();

        return is_numeric($id) ? (int) $id : $id;
    }
}
