<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\Dispatcher;
use PDO;
use Spawn\Laravel\Database\AsyncSqliteConnection;
use Spawn\Laravel\Database\PoolAttributes;
use Spawn\Laravel\Tests\Fixtures\WindowRow;

use function Async\delay;

/**
 * The id of an inserted row on SQLite behind the PDO pool. The pool takes the connection back as soon as
 * the insert's statement is gone, and SQLite keeps the last id on that connection.
 */
class PooledInsertIdTest extends AsyncTestCase
{
    private string $file;

    private AsyncSqliteConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('PDO::ATTR_POOL_ENABLED')) {
            $this->markTestSkipped('needs the PDO pool');
        }

        $this->file = tempnam(sys_get_temp_dir(), 'spawn-insert-id');

        $plain = new PDO('sqlite:'.$this->file);
        $plain->exec('create table window_rows (id integer primary key autoincrement, name text, created_at text, updated_at text)');
        $plain->exec("insert into window_rows (id, name) values (40, 'before')");

        $pool = new PDO('sqlite:'.$this->file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            + PoolAttributes::forPool(['min' => 1, 'max' => 4, 'healthcheck_interval' => 0]));

        $this->connection = new AsyncSqliteConnection($pool, $this->file, '', ['name' => 'sqlite', 'driver' => 'sqlite']);
        $this->connection->bootCompleted();
    }

    protected function tearDown(): void
    {
        Model::unsetConnectionResolver();

        if (isset($this->file)) {
            unset($this->connection);
            unlink($this->file);
        }

        parent::tearDown();
    }

    public function test_insert_get_id_answers_the_id_of_the_row(): void
    {
        $id = $this->inRequest(fn () => $this->connection->table('window_rows')->insertGetId(['name' => 'new']));

        $this->assertSame(41, $id);
    }

    public function test_a_created_model_has_its_id(): void
    {
        $resolver = new ConnectionResolver(['sqlite' => $this->connection]);
        $resolver->setDefaultConnection('sqlite');
        Model::setConnectionResolver($resolver);

        $row = $this->inRequest(static fn () => WindowRow::create(['name' => 'new']));

        $this->assertSame(41, $row->id);
        $this->assertSame('new', $this->inRequest(static fn () => WindowRow::find(41))?->name);
    }

    public function test_insert_get_id_inside_a_transaction(): void
    {
        $id = $this->inRequest(fn () => $this->connection->transaction(
            fn () => $this->connection->table('window_rows')->insertGetId(['name' => 'new'])
        ));

        $this->assertSame(41, $id);
    }

    /** Laravel's own way for a raw insert, DB::getPdo()->lastInsertId(), has no connection left to ask. */
    public function test_the_connection_tells_the_id_of_a_raw_insert(): void
    {
        $id = $this->inRequest(function () {
            $this->connection->insert('insert into window_rows (name) values (?)', ['new']);

            return $this->connection->getLastInsertId();
        });

        $this->assertSame('41', $id);
    }

    /** A QueryExecuted listener runs between the insert and the read of its id, and may suspend. */
    public function test_two_requests_inserting_at_once_get_their_own_ids(): void
    {
        $this->connection->setEventDispatcher($events = new Dispatcher());
        $events->listen(QueryExecuted::class, static fn () => delay(20));

        $insert = fn (string $name) => fn () => [
            $name => $this->connection->table('window_rows')->insertGetId(['name' => $name]),
        ];

        $ids = array_merge(...array_values($this->runParallel([$insert('a'), $insert('b')])));
        $rows = (new PDO('sqlite:'.$this->file))
            ->query('select name, id from window_rows where id > 40 order by name')->fetchAll(PDO::FETCH_KEY_PAIR);

        $this->assertSame(array_map('intval', $rows), $ids);
    }

    public function test_outside_async_mode_the_id_is_read_from_the_pdo(): void
    {
        $connection = new AsyncSqliteConnection(new PDO('sqlite:'.$this->file), $this->file, '', ['name' => 'plain']);

        \Illuminate\Container\Container::setInstance(null);

        $this->assertSame(41, $connection->table('window_rows')->insertGetId(['name' => 'new']));
        $this->assertSame('41', $connection->getLastInsertId());
    }
}
