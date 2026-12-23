<?php

namespace Spawn\Laravel\Tests;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Facade;
use PDO;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\RequestContext;
use Spawn\Laravel\Foundation\WorkerBootstrap;

/**
 * A worker with a pooled SQLite database `tenant`, and one database file per tenant whose table `who` holds its name.
 */
trait BootsTenantWorker
{
    private const DATABASES = ['central', 'a', 'b', 'c'];

    private string $directory;

    private AsyncApplication $app;

    private DatabaseManager $db;

    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('PDO::ATTR_POOL_ENABLED')) {
            $this->markTestSkipped('needs the PDO pool');
        }

        $this->directory = sys_get_temp_dir().'/spawn-tenant-worker-'.getmypid();
        mkdir($this->directory);

        foreach (self::DATABASES as $name) {
            $pdo = new PDO('sqlite:'.$this->file($name));
            $pdo->exec("create table who (name text); insert into who values ('$name')");
        }
    }

    protected function tearDown(): void
    {
        unset($this->app, $this->db);
        Container::setInstance(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        (function () {
            static::$resolvers = [];
        })->bindTo(null, Connection::class)();

        if (isset($this->directory)) {
            array_map(unlink(...), glob($this->directory.'/*'));
            rmdir($this->directory);
        }

        parent::tearDown();
    }

    private function file(string $database): string
    {
        return $this->directory.'/'.$database.'.sqlite';
    }

    /** @return array<string, mixed> settings written from scratch, as an application gives them to DB::build() */
    private function settings(string $database): array
    {
        return ['driver' => 'sqlite', 'database' => $this->file($database), 'prefix' => '', 'busy_timeout' => 1000];
    }

    /**
     * Boot the application and start it as a worker does.
     *
     * @param  list<class-string>  $early  providers registered before the package's
     * @param  list<class-string>  $late  providers registered after it
     * @param  Closure(AsyncApplication): void|null  $atBoot  runs once the application has booted, before start-up
     * @param  array<string, mixed>  $config
     */
    private function startWorker(
        array $early = [],
        array $late = [],
        ?Closure $atBoot = null,
        array $config = [],
        bool $serve = true,
    ): void {
        $this->app = $this->appWithConfig($config + [
            'app' => ['key' => 'base64:'.base64_encode(str_repeat('k', 32))],
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => true, 'min' => 1, 'max' => 4, 'healthcheck_interval' => 0]],
            'database' => ['default' => 'tenant', 'connections' => ['tenant' => $this->settings('central')]],
        ]);
        $this->app->instance('files', new \Illuminate\Filesystem\Filesystem());
        Facade::setFacadeApplication($this->app);
        Facade::clearResolvedInstances();

        foreach ([
            \Illuminate\Events\EventServiceProvider::class,
            \Illuminate\Database\DatabaseServiceProvider::class,
            ...$early,
            \Spawn\Laravel\AsyncServiceProvider::class,
            ...$late,
        ] as $provider) {
            $this->app->register($provider);
        }

        $this->app->boot();
        $this->db = $this->app->make('db');
        $atBoot?->__invoke($this->app);

        if ($serve) {
            $this->serve();
        }
    }

    /** The steps of WorkerBootstrap::run() that need no more services than this application has. */
    private function serve(): void
    {
        $app = $this->app;
        (static fn () => self::configureDatabasePool($app))->bindTo(null, WorkerBootstrap::class)();
        $app->make('config')->bootCompleted();
        $app->enableAsyncMode();
    }

    /** Run a request with the boundary a server gives it, and return what it returned. */
    private function request(Closure $handler): mixed
    {
        return $this->requests([$handler])[0];
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, Closure>  $handlers  served at once
     * @return array<TKey, mixed>
     */
    private function requests(array $handlers): array
    {
        return $this->runParallel(array_map(static fn (Closure $handler) => static function () use ($handler) {
            RequestContext::begin();

            return $handler();
        }, $handlers));
    }

    /** The usual switch to a tenant's database: the settings of a configured connection, and a purge. */
    private function switchTo(string $tenant): void
    {
        $this->app->make('config')->set('database.connections.tenant.database', $this->file($tenant));
        $this->db->purge('tenant');
    }

    private function who(string $connection = 'tenant'): string
    {
        return self::nameIn($this->db->connection($connection));
    }

    private static function nameIn(Connection $connection): string
    {
        return $connection->table('who')->orderBy('rowid')->value('name');
    }

    /** How many files of the database this process has open. */
    private function openFiles(string $database): int
    {
        $open = 0;

        foreach (scandir('/proc/self/fd') as $fd) {
            $open += (int) (@readlink('/proc/self/fd/'.$fd) === $this->file($database));
        }

        return $open;
    }
}
