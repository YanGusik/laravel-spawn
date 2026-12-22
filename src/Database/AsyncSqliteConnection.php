<?php

namespace Spawn\Laravel\Database;

use Illuminate\Database\SQLiteConnection;

class AsyncSqliteConnection extends SQLiteConnection
{
    use CoroutineTransactions;
    use RemembersInsertId;

    protected function getDefaultPostProcessor()
    {
        return new AsyncSqliteProcessor();
    }
}
