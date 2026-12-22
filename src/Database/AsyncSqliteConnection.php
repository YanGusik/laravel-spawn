<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\SQLiteConnection;

class AsyncSqliteConnection extends SQLiteConnection
{
    use CoroutineTransactions;

    /**
     * Laravel's, with the id of the row read before the statement is gone, as MySqlConnection::insert() does.
     *
     * Outside a transaction the pool takes the physical connection back with the statement, and SQLite keeps
     * the last id on that connection: asked after the insert, the pooled handle answers false.
     */
    public function insert($query, $bindings = [])
    {
        if (! $this->isAsyncMode()) {
            return parent::insert($query, $bindings);
        }

        return $this->run($query, $bindings, function ($query, $bindings) {
            if ($this->pretending()) {
                return true;
            }

            $pdo = $this->getPdo();
            $statement = $pdo->prepare($query);

            $this->bindValues($statement, $this->prepareBindings($bindings));

            $this->recordsHaveBeenModified();

            $result = $statement->execute();

            $this->coroutineState()->lastInsertId = $pdo->lastInsertId();

            return $result;
        });
    }

    /**
     * The id of the row the calling coroutine's last insert() added: what `getPdo()->lastInsertId()` answers
     * without the pool.
     */
    public function getLastInsertId(): string|false|null
    {
        return $this->isAsyncMode()
            ? $this->coroutineState()->lastInsertId
            : $this->getPdo()->lastInsertId();
    }

    protected function getDefaultPostProcessor()
    {
        return new AsyncSqliteProcessor();
    }
}
