<?php

namespace Spawn\Laravel\Database;

/**
 * Keeps the id of the row an insert added with the coroutine that ran it.
 *
 * It is read before the statement is gone: outside a transaction the pool takes the physical connection back
 * with the statement, and the pooled handle asked afterwards answers false. And it is not kept on the
 * Connection, as Laravel's MySqlConnection does: a listener of QueryExecuted runs between the insert and
 * insertGetId()'s read of the id, and while it waits another request's insert would overwrite it.
 *
 * Used next to CoroutineTransactions, which provides isAsyncMode() and coroutineState().
 */
trait RemembersInsertId
{
    /**
     * Checklist: MySqlConnection::insert(); a Laravel upgrade that changes it is carried here.
     *
     * @param  string  $query
     * @param  array  $bindings
     * @param  string|null  $sequence
     * @return bool
     */
    public function insert($query, $bindings = [], $sequence = null)
    {
        if (! $this->isAsyncMode()) {
            return parent::insert($query, $bindings, $sequence);
        }

        return $this->run($query, $bindings, function ($query, $bindings) use ($sequence) {
            if ($this->pretending()) {
                return true;
            }

            $pdo = $this->getPdo();
            $statement = $pdo->prepare($query);

            $this->bindValues($statement, $this->prepareBindings($bindings));

            $this->recordsHaveBeenModified();

            $result = $statement->execute();

            $this->coroutineState()->lastInsertId = $pdo->lastInsertId($sequence);

            return $result;
        });
    }

    /**
     * The id of the row the calling coroutine's last insert() added.
     *
     * @return string|int|false|null
     */
    public function getLastInsertId()
    {
        if ($this->isAsyncMode()) {
            return $this->coroutineState()->lastInsertId;
        }

        // SQLiteConnection has no such method.
        return method_exists(parent::class, 'getLastInsertId')
            ? parent::getLastInsertId()
            : $this->getPdo()->lastInsertId();
    }
}
