<?php

namespace Spawn\Laravel\Tests;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use PDO;
use Spawn\Laravel\Database\AsyncMySqlConnection;
use Spawn\Laravel\Database\AsyncSqliteConnection;
use Spawn\Laravel\Foundation\RequestContext;

use function Async\await;
use function Async\delay;
use function Async\spawn;

/**
 * A connection is one object per worker, shared by every coroutine of every request; what Laravel keeps on
 * it per request belongs to that request or to that coroutine.
 *
 * Request scope: the query log and whether it is on, the sticky "records modified" flag, the total query
 * duration and which duration handlers have fired, useWriteConnectionWhenReading(). Coroutine scope:
 * pretend(), usingWritePdo(), the PDO a transaction began on and which PDO was handed out last.
 *
 * Each closure given to runParallel() is a request of its own; request() marks it as one, the way DevServer
 * does, so the coroutines it spawns share its request state.
 */
class ConnectionStateIsolationTest extends AsyncTestCase
{
    /** A container a previous test left in async mode would switch the sync-mode cases here to async. */
    protected function setUp(): void
    {
        parent::setUp();

        \Illuminate\Container\Container::setInstance(null);
    }

    protected function tearDown(): void
    {
        (function () {
            static::$resolvers = [];
        })->bindTo(null, Connection::class)();

        parent::tearDown();
    }

    private function sqlite(array $config = []): AsyncSqliteConnection
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('create table users (name text)');

        return new AsyncSqliteConnection($pdo, ':memory:', '', $config + ['name' => 'test', 'driver' => 'sqlite']);
    }

    private function rows(Connection $connection): array
    {
        return array_column($connection->getPdo()->query('select name from users')->fetchAll(), 'name');
    }

    /** A request handler: marks its scope as the request's own before running $fn. */
    private function request(Closure $fn): Closure
    {
        return function () use ($fn) {
            RequestContext::begin();

            return $fn();
        };
    }

    // ── pretend() ────────────────────────────────────────────────────────────

    public function test_a_pretending_coroutine_does_not_stop_a_siblings_write(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => fn () => $connection->pretend(function () {
                delay(50);
            }),
            'b' => function () use ($connection) {
                delay(10);

                return $connection->insert('insert into users (name) values (?)', ['written']);
            },
        ]);

        $this->assertSame(['written'], $this->rows($connection), 'the sibling write was pretended');
        $this->assertSame([], $results['a'], "the sibling's insert was captured by another coroutine's pretend()");
    }

    public function test_pretend_returns_the_queries_of_its_own_callback(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => fn () => $connection->pretend(function (Connection $connection) {
                $connection->insert('insert into users (name) values (?)', ['pretended']);
            }),
        ]);

        $this->assertSame([], $this->rows($connection));
        $this->assertCount(1, $results['a']);
        $this->assertSame("insert into users (name) values ('pretended')", $results['a'][0]['query']);
    }

    public function test_without_pretending_writes_inside_pretend(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $this->runParallel([
            'a' => fn () => $connection->pretend(function (Connection $connection) {
                $connection->withoutPretending(
                    fn () => $connection->insert('insert into users (name) values (?)', ['real'])
                );
                $connection->insert('insert into users (name) values (?)', ['pretended']);
            }),
        ]);

        $this->assertSame(['real'], $this->rows($connection));
    }

    // ── The query log ────────────────────────────────────────────────────────

    public function test_a_query_log_records_its_own_request_alone(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection) {
                $connection->enableQueryLog();
                $connection->select('select ?', ['tenant_a']);
                delay(50);

                return array_column($connection->getQueryLog(), 'bindings');
            }),
            'b' => $this->request(function () use ($connection) {
                delay(10);
                $connection->select('select ?', ['tenant_b_secret']);

                return ['logging' => $connection->logging(), 'log' => $connection->getQueryLog()];
            }),
        ]);

        $this->assertSame([['tenant_a']], $results['a'], "request a's log recorded request b's query");
        $this->assertSame(['logging' => false, 'log' => []], $results['b']);
    }

    public function test_the_coroutines_of_one_request_share_its_query_log(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection) {
                $connection->enableQueryLog();
                await(spawn(fn () => $connection->select('select ?', ['child'])));

                return array_column($connection->getQueryLog(), 'bindings');
            }),
        ]);

        $this->assertSame([['child']], $results['a']);
    }

    public function test_a_query_log_switched_on_at_boot_is_on_in_every_request(): void
    {
        $connection = $this->sqlite();
        $connection->enableQueryLog();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(fn () => $connection->logging()),
            'b' => $this->request(fn () => $connection->logging()),
        ]);

        $this->assertSame(['a' => true, 'b' => true], $results);
    }

    // ── Which PDO reads go to ────────────────────────────────────────────────

    public function test_a_write_in_one_request_does_not_make_another_sticky(): void
    {
        $connection = $this->sqlite(['sticky' => true]);
        $readPdo = new PDO('sqlite::memory:');
        $connection->setReadPdo($readPdo);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection, $readPdo) {
                $connection->insert('insert into users (name) values (?)', ['x']);

                return [
                    'own' => $connection->getReadPdo() === $readPdo,
                    'child' => await(spawn(fn () => $connection->getReadPdo() === $readPdo)),
                ];
            }),
            'b' => $this->request(function () use ($connection, $readPdo) {
                delay(20);

                return $connection->getReadPdo() === $readPdo;
            }),
        ]);

        $this->assertSame(['own' => false, 'child' => false], $results['a'], 'a request reads its own writes');
        $this->assertTrue($results['b'], "request b is pinned to the write PDO by request a's write");
    }

    public function test_reading_from_the_write_connection_is_set_per_request(): void
    {
        $connection = $this->sqlite();
        $readPdo = new PDO('sqlite::memory:');
        $connection->setReadPdo($readPdo);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection, $readPdo) {
                $connection->useWriteConnectionWhenReading();
                delay(50);

                return $connection->getReadPdo() === $readPdo;
            }),
            'b' => $this->request(function () use ($connection, $readPdo) {
                delay(10);

                return $connection->getReadPdo() === $readPdo;
            }),
        ]);

        $this->assertSame(['a' => false, 'b' => true], $results);
    }

    public function test_using_the_write_pdo_is_set_per_coroutine(): void
    {
        $connection = $this->sqlite();
        $readPdo = new PDO('sqlite::memory:');
        $connection->setReadPdo($readPdo);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection, $readPdo) {
                return $connection->usingWritePdo(function () use ($connection, $readPdo) {
                    $sibling = spawn(fn () => $connection->getReadPdo() === $readPdo);
                    delay(20);

                    return ['own' => $connection->getReadPdo() === $readPdo, 'sibling' => await($sibling)];
                });
            }),
        ]);

        $this->assertSame(['own' => false, 'sibling' => true], $results['a']);
    }

    public function test_the_type_of_the_last_pdo_is_kept_per_coroutine(): void
    {
        $connection = $this->sqlite();
        $connection->setReadPdo(new PDO('sqlite::memory:'));
        $connection->bootCompleted();

        $latest = Closure::bind(fn () => $this->latestReadWriteTypeUsed(), $connection, Connection::class);

        $results = $this->runParallel([
            'a' => function () use ($connection, $latest) {
                $connection->getReadPdo();
                delay(50);

                return $latest();
            },
            'b' => function () use ($connection) {
                delay(10);
                $connection->getPdo();
            },
        ]);

        $this->assertSame('read', $results['a']);
    }

    // ── Query duration ───────────────────────────────────────────────────────

    public function test_the_total_query_duration_is_per_request(): void
    {
        $connection = $this->sqlite();
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => $this->request(function () use ($connection) {
                $connection->logQuery('select 1', [], 30.0);
                await(spawn(fn () => $connection->logQuery('select 2', [], 5.0)));
                delay(50);

                return $connection->totalQueryDuration();
            }),
            'b' => $this->request(function () use ($connection) {
                delay(10);
                $connection->logQuery('select 3', [], 100.0);

                return $connection->totalQueryDuration();
            }),
        ]);

        $this->assertSame(['a' => 35.0, 'b' => 100.0], $results);
    }

    public function test_a_duration_handler_registered_at_boot_fires_once_in_every_request(): void
    {
        $connection = $this->sqlite();
        $connection->setEventDispatcher(new \Illuminate\Events\Dispatcher());

        $fired = [];
        $connection->whenQueryingForLongerThan(10, function () use (&$fired) {
            $fired[] = RequestContext::current();
        });

        $connection->bootCompleted();

        $this->runParallel([
            'a' => $this->request(function () use ($connection) {
                $connection->logQuery('select 1', [], 20.0);
                $connection->logQuery('select 2', [], 20.0);
            }),
        ]);
        $this->runParallel([
            'b' => $this->request(function () use ($connection) {
                $connection->logQuery('select 3', [], 5.0);
                $connection->logQuery('select 4', [], 6.0);
            }),
        ]);

        $this->assertCount(2, $fired, 'once in each request: the first over the threshold, the second at its sum');
        $this->assertNotSame($fired[0], $fired[1]);
    }

    public function test_a_duration_handler_registered_in_a_request_ends_with_it(): void
    {
        $connection = $this->sqlite();
        $connection->setEventDispatcher(new \Illuminate\Events\Dispatcher());
        $connection->bootCompleted();

        $fired = 0;

        $this->runParallel([
            'a' => $this->request(function () use ($connection, &$fired) {
                $connection->whenQueryingForLongerThan(10, function () use (&$fired) {
                    $fired++;
                });
                $connection->logQuery('select 1', [], 20.0);
            }),
        ]);
        $this->runParallel([
            'b' => $this->request(function () use ($connection) {
                $connection->allowQueryDurationHandlersToRunAgain();
                $connection->logQuery('select 2', [], 20.0);
            }),
        ]);

        $this->assertSame(1, $fired, "request a's handler fired in request b");
    }

    // ── The PDO handle ───────────────────────────────────────────────────────

    /**
     * Two coroutines meeting a lazy PDO both resolve it, and a connect suspends: the one finishing second
     * must not replace the handle the first already began a transaction on.
     */
    public function test_a_lazy_pdo_is_resolved_into_one_handle(): void
    {
        $handles = [];
        $resolver = function () use (&$handles) {
            delay(count($handles) === 0 ? 50 : 10);

            return $handles[] = new PDO('sqlite::memory:');
        };

        $connection = new AsyncSqliteConnection($resolver, ':memory:', '', ['name' => 'test', 'driver' => 'sqlite']);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                $connection->beginTransaction();
                $began = $connection->getPdo();
                delay(80);

                return ['began' => $began, 'now' => $connection->getPdo(), 'open' => $began->inTransaction()];
            },
            'b' => fn () => $connection->getPdo(),
        ]);

        $this->assertSame($results['a']['began'], $results['b'], 'the two coroutines got two handles');
        $this->assertSame($results['a']['began'], $results['a']['now']);
        $this->assertTrue($results['a']['open']);
    }

    /**
     * A sibling's lost connection reconnects the worker-wide handle. A transaction already open stays on
     * the handle it began on: on the new one it would run in autocommit and its rollBack would do nothing.
     */
    public function test_a_reconnect_by_a_sibling_leaves_an_open_transaction_on_its_handle(): void
    {
        $began = new RecordingPdo();
        $connection = new AsyncMySqlConnection($began, 'test', '', ['name' => 'test']);
        $connection->bootCompleted();

        $fresh = new RecordingPdo();
        $connection->setReconnector(fn (Connection $connection) => $connection->setPdo($fresh));

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                $connection->beginTransaction();
                delay(50);
                $during = $connection->getPdo();
                $connection->rollBack();

                return ['during' => $during, 'after' => $connection->getPdo()];
            },
            'b' => function () use ($connection, $began) {
                delay(10);
                $began->loseNextStatement = true;

                return $connection->statement('update users set name = ?', ['b']);
            },
        ]);

        $this->assertSame($began, $results['a']['during'], 'the transaction moved to the reconnected handle');
        $this->assertSame(['BEGIN', 'ROLLBACK'], $began->log);
        $this->assertSame($fresh, $results['a']['after'], 'outside the transaction the coroutine takes the new one');
        $this->assertTrue($results['b']);
    }

    /** A sibling's disconnect() empties the shared handle; the transaction goes on, on its own. */
    public function test_a_disconnect_by_a_sibling_leaves_an_open_transaction_on_its_handle(): void
    {
        $began = new RecordingPdo();
        $connection = new AsyncMySqlConnection($began, 'test', '', ['name' => 'test']);
        $connection->bootCompleted();

        $fresh = new RecordingPdo();
        $connection->setReconnector(fn (Connection $connection) => $connection->setPdo($fresh));

        $this->runParallel([
            'a' => function () use ($connection) {
                $connection->beginTransaction();
                delay(50);
                $connection->statement('update users set name = ?', ['a']);
                $connection->commit();
            },
            'b' => function () use ($connection) {
                delay(10);
                $connection->disconnect();
            },
        ]);

        $this->assertSame(['BEGIN', 'update users set name = ?', 'COMMIT'], $began->log);
        $this->assertSame([], $fresh->log);
    }

    /**
     * The server dropped the transaction with the connection. A statement run after that would autocommit
     * on whatever link the pool hands out next, so it is refused until the transaction is rolled back.
     */
    public function test_a_transaction_whose_connection_was_lost_refuses_further_statements(): void
    {
        $pdo = new RecordingPdo();
        $connection = new AsyncMySqlConnection($pdo, 'test', '', ['name' => 'test']);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($connection, $pdo) {
                $connection->beginTransaction();
                $pdo->loseNextStatement = true;

                try {
                    $connection->statement('update users set name = ?', ['lost']);
                } catch (QueryException) {
                }

                try {
                    $connection->statement('update users set name = ?', ['after']);
                    $after = 'ran';
                } catch (LostConnectionException) {
                    $after = 'refused';
                }

                try {
                    $connection->beginTransaction();
                    $savepoint = 'created';
                } catch (LostConnectionException) {
                    $savepoint = 'refused';
                }

                $connection->rollBack(0);
                $level = $connection->transactionLevel();
                $connection->statement('update users set name = ?', ['next']);

                return ['after' => $after, 'savepoint' => $savepoint, 'level' => $level];
            },
        ]);

        $this->assertSame(['after' => 'refused', 'savepoint' => 'refused', 'level' => 0], $results['a']);
        $this->assertSame(['BEGIN', 'update users set name = ?'], $pdo->log);
    }

    public function test_a_savepoint_lost_with_the_connection_marks_the_transaction_lost(): void
    {
        $pdo = new RecordingPdo();
        $connection = new AsyncMySqlConnection($pdo, 'test', '', ['name' => 'test']);
        $connection->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($connection, $pdo) {
                $connection->beginTransaction();
                $pdo->loseNextStatement = true;

                try {
                    $connection->beginTransaction();
                } catch (\PDOException) {
                }

                try {
                    $connection->statement('update users set name = ?', ['after']);
                    $after = 'ran';
                } catch (LostConnectionException) {
                    $after = 'refused';
                }

                $connection->rollBack();

                return ['after' => $after, 'level' => $connection->transactionLevel()];
            },
        ]);

        $this->assertSame(['after' => 'refused', 'level' => 0], $results['a']);
    }

    // ── A pool that cannot replace a dead link ───────────────────────────────

    /** What a pooled PDO throws when the link it opens to replace a dead one is refused. */
    private function acquireFailure(): \PDOException
    {
        return new \PDOException(
            'SQLSTATE[HY000]: General error: Failed to acquire connection from pool',
            0,
            new \PDOException('SQLSTATE[HY000] [2002] Connection refused'),
        );
    }

    private function reconnectingConnection(RecordingPdo $pdo, RecordingPdo $fresh): AsyncMySqlConnection
    {
        $connection = new AsyncMySqlConnection($pdo->pooled(5), 'test', '', ['name' => 'test']);
        $connection->bootCompleted();
        $connection->setReconnector(fn (Connection $connection) => $connection->setPdo($fresh));

        return $connection;
    }

    public function test_a_statement_the_pool_found_no_link_for_is_retried_on_the_same_pool(): void
    {
        $pdo = new RecordingPdo();
        $fresh = new RecordingPdo();
        $connection = $this->reconnectingConnection($pdo, $fresh);
        $pdo->failNextWith = $this->acquireFailure();

        $results = $this->runParallel([
            'a' => fn () => $connection->statement('update users set name = ?', ['a']),
        ]);

        $this->assertTrue($results['a']);
        $this->assertSame(['update users set name = ?'], $pdo->log);
        $this->assertSame([], $fresh->log, 'the pool was replaced');
    }

    public function test_a_begin_the_pool_found_no_link_for_is_retried_on_the_same_pool(): void
    {
        $pdo = new RecordingPdo();
        $fresh = new RecordingPdo();
        $connection = $this->reconnectingConnection($pdo, $fresh);
        $pdo->failNextWith = $this->acquireFailure();

        $this->runParallel([
            'a' => function () use ($connection) {
                $connection->beginTransaction();
                $connection->commit();
            },
        ]);

        $this->assertSame(['BEGIN', 'COMMIT'], $pdo->log);
        $this->assertSame([], $fresh->log, 'the pool was replaced');
    }

    /** A cancellation carries the driver's error as its previous exception too, and is not a lost connection. */
    public function test_a_begin_cancelled_while_the_pool_opens_a_link_is_not_retried(): void
    {
        $pdo = new RecordingPdo();
        $fresh = new RecordingPdo();
        $connection = $this->reconnectingConnection($pdo, $fresh);
        $pdo->failNextWith = new \Async\AsyncCancellation(
            'Coroutine cancelled',
            0,
            new \PDOException(
                'SQLSTATE[HY000] [2006] MySQL server has gone away',
                0,
                new \PDOException('SQLSTATE[HY000]: General error: Failed to acquire connection from pool'),
            ),
        );

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                try {
                    $connection->beginTransaction();

                    return 'began';
                } catch (\Async\AsyncCancellation) {
                    return 'cancelled';
                }
            },
        ]);

        $this->assertSame('cancelled', $results['a']);
        $this->assertSame([], $pdo->log);
        $this->assertSame([], $fresh->log);
    }

    public function test_a_transaction_the_pool_found_no_link_for_is_lost(): void
    {
        $pdo = new RecordingPdo();
        $connection = $this->reconnectingConnection($pdo, new RecordingPdo());

        $results = $this->runParallel([
            'a' => function () use ($connection, $pdo) {
                $connection->beginTransaction();
                $pdo->failNextWith = $this->acquireFailure();

                try {
                    $connection->statement('update users set name = ?', ['lost']);
                } catch (QueryException) {
                }

                try {
                    $connection->statement('update users set name = ?', ['after']);
                    $after = 'ran';
                } catch (LostConnectionException) {
                    $after = 'refused';
                }

                $connection->rollBack();

                return $after;
            },
        ]);

        $this->assertSame('refused', $results['a']);
    }

    /** The pool says the same when it is closed or cannot hand out a link at all; only the cause it wraps tells. */
    public function test_a_pool_failure_that_wraps_no_lost_connection_is_not_retried(): void
    {
        $pdo = new RecordingPdo();
        $fresh = new RecordingPdo();
        $connection = $this->reconnectingConnection($pdo, $fresh);
        $pdo->failNextWith = new \PDOException('SQLSTATE[HY000]: General error: Failed to acquire connection from pool');

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                try {
                    return $connection->statement('update users set name = ?', ['a']);
                } catch (QueryException $e) {
                    return $e->getPrevious()->getMessage();
                }
            },
        ]);

        $this->assertStringContainsString('Failed to acquire connection from pool', $results['a']);
        $this->assertSame([], $fresh->log);
    }

    // ── Idle links the server closed ─────────────────────────────────────────

    private function pooledConnection(RecordingPdo $pdo, int $max, int &$reconnects): AsyncMySqlConnection
    {
        $connection = new AsyncMySqlConnection($pdo->pooled($max), 'test', '', ['name' => 'test']);
        $connection->bootCompleted();
        $connection->setReconnector(function (Connection $connection) use (&$reconnects) {
            $reconnects++;
            $connection->setPdo(new RecordingPdo());
        });

        return $connection;
    }

    public function test_a_statement_that_meets_a_dead_idle_link_runs_on_the_same_pool(): void
    {
        $reconnects = 0;
        $pdo = new RecordingPdo();
        $connection = $this->pooledConnection($pdo, 5, $reconnects);
        $pdo->deadLinks = 1;

        $results = $this->runParallel([
            'a' => fn () => $connection->statement('update users set name = ?', ['a']),
        ]);

        $this->assertTrue($results['a']);
        $this->assertSame(['update users set name = ?'], $pdo->log);
        $this->assertSame(0, $reconnects, 'the pool was replaced');
    }

    public function test_a_begin_that_meets_a_dead_idle_link_runs_on_the_same_pool(): void
    {
        $reconnects = 0;
        $pdo = new RecordingPdo();
        $connection = $this->pooledConnection($pdo, 5, $reconnects);
        $pdo->deadLinks = 1;

        $this->runParallel([
            'a' => function () use ($connection) {
                $connection->beginTransaction();
                $connection->commit();
            },
        ]);

        $this->assertSame(['BEGIN', 'COMMIT'], $pdo->log);
        $this->assertSame(0, $reconnects, 'the pool was replaced');
    }

    /** Each coroutine that loses its link asks the shared pool for another; none of them builds a pool. */
    public function test_coroutines_that_meet_dead_idle_links_keep_the_pool(): void
    {
        $reconnects = 0;
        $pdo = new RecordingPdo();
        $connection = $this->pooledConnection($pdo, 5, $reconnects);

        $requests = [];

        for ($i = 0; $i < 20; $i++) {
            $requests[$i] = function () use ($connection, $pdo, $i) {
                $pdo->deadLinks = 1;

                return $connection->statement('update users set name = ?', [$i]);
            };
        }

        $results = $this->runParallel($requests);

        $this->assertSame(array_fill(0, 20, true), $results);
        $this->assertCount(20, $pdo->log);
        $this->assertSame(0, $reconnects, 'the pool was replaced');
    }

    /**
     * The statement is asked for once more, as Laravel retries, and no further: the driver reports the same error
     * when the server ran the statement and then lost the link.
     */
    public function test_a_statement_is_asked_for_again_once(): void
    {
        $reconnects = 0;
        $pdo = new RecordingPdo();
        $connection = $this->pooledConnection($pdo, 5, $reconnects);
        $pdo->deadLinks = 2;

        $results = $this->runParallel([
            'a' => function () use ($connection) {
                try {
                    return $connection->statement('update users set name = ?', ['a']);
                } catch (QueryException $e) {
                    return $e->getPrevious()->errorInfo[1];
                }
            },
        ]);

        $this->assertSame(2006, $results['a']);
        $this->assertSame([], $pdo->log);
        $this->assertSame(0, $reconnects, 'the pool was replaced');
    }

    /** A server gone read-only after a failover keeps its links open: only a reconnect reaches the new primary. */
    public function test_a_lost_connection_the_driver_keeps_the_link_for_reconnects(): void
    {
        $reconnects = 0;
        $pdo = new RecordingPdo();
        $connection = $this->pooledConnection($pdo, 5, $reconnects);
        $pdo->failNextWith = RecordingPdo::driverError(1290, 'The MySQL server is running with the --read-only option so it cannot execute this statement');

        $this->runParallel([
            'a' => function () use ($connection) {
                try {
                    $connection->statement('update users set name = ?', ['a']);
                } catch (QueryException) {
                }
            },
        ]);

        $this->assertSame(1, $reconnects);
        $this->assertSame([], $pdo->log);
    }

    // ── Outside async mode ───────────────────────────────────────────────────

    public function test_outside_async_mode_the_state_stays_on_the_connection(): void
    {
        $connection = $this->sqlite(['sticky' => true]);
        $readPdo = new PDO('sqlite::memory:');
        $connection->setReadPdo($readPdo);

        $connection->enableQueryLog();
        $connection->insert('insert into users (name) values (?)', ['x']);

        $this->assertCount(1, $connection->getQueryLog());
        $this->assertTrue($connection->hasModifiedRecords());
        $this->assertNotSame($readPdo, $connection->getReadPdo());
        $this->assertCount(1, $connection->pretend(fn ($c) => $c->select('select 1')));
    }
}

/**
 * A PDO that records transaction control and statements in $log, and fails the next statement with a
 * dropped server connection when asked. It never connects.
 */
class RecordingPdo extends PDO
{
    /** @var list<string> */
    public array $log = [];

    public bool $loseNextStatement = false;

    /** How many of the next statements and BEGINs find their link gone, as idle links the server closed do. */
    public int $deadLinks = 0;

    /** Thrown by the next statement or BEGIN instead of running it, when set. */
    public ?\Throwable $failNextWith = null;

    private bool $open = false;

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        $this->failIfAsked();
        $this->log[] = 'BEGIN';

        return $this->open = true;
    }

    public function commit(): bool
    {
        $this->log[] = 'COMMIT';
        $this->open = false;

        return true;
    }

    public function rollBack(): bool
    {
        $this->log[] = 'ROLLBACK';
        $this->open = false;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->open;
    }

    public function exec(string $statement): int|false
    {
        $this->loseIfAsked();
        $this->log[] = $statement;

        return 0;
    }

    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->loseIfAsked();
        $this->log[] = $query;

        return new class extends \PDOStatement {
            public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
            {
                return true;
            }

            public function execute(?array $params = null): bool
            {
                return true;
            }
        };
    }

    /** @var list<\Throwable> Thrown, in order, by the next statements and BEGINs. */
    public array $failures = [];

    private function failIfAsked(): void
    {
        if ($this->failures !== []) {
            throw array_shift($this->failures);
        }

        if ($this->deadLinks > 0) {
            $this->deadLinks--;

            throw self::driverError(2006, 'MySQL server has gone away');
        }

        if ($this->failNextWith !== null) {
            $failure = $this->failNextWith;
            $this->failNextWith = null;

            throw $failure;
        }
    }

    /** A PDOException as pdo_mysql throws it, with the driver's code in errorInfo. */
    public static function driverError(int $code, string $message, string $sqlState = 'HY000'): \PDOException
    {
        $e = new \PDOException("SQLSTATE[$sqlState]: General error: $code $message");
        $e->errorInfo = [$sqlState, $code, $message];

        return $e;
    }

    /** The pool's attributes, as a pooled PDO answers them; none unless a test sets them. */
    public array $attributes = [];

    public function getAttribute(int $attribute): mixed
    {
        return $this->attributes[$attribute] ?? false;
    }

    public function pooled(int $max): static
    {
        $this->attributes = [PDO::ATTR_POOL_ENABLED => true, PDO::ATTR_POOL_MAX => $max];

        return $this;
    }

    private function loseIfAsked(): void
    {
        $this->failIfAsked();

        if ($this->loseNextStatement) {
            $this->loseNextStatement = false;

            throw self::driverError(2006, 'MySQL server has gone away');
        }
    }
}
