<?php

namespace Spawn\Laravel\Foundation;

use Illuminate\Contracts\Foundation\Application;
use Spawn\Laravel\Database\Eloquent\EloquentOverrides;
use Spawn\Laravel\Database\PoolAttributes;
use Spawn\Laravel\Database\PoolInitSql;

/**
 * Everything a worker does between a booted application and its first request.
 *
 * The three servers each need exactly this, which is why it is here rather than in one
 * of them: they differ in how they accept a connection and in nothing else about start-up.
 *
 * The order is the point. The pools are configured first, the adapters are told that
 * boot is over next, and async mode is switched on last — because switching one on is
 * what makes a write per-request, and bootstrap has no request. Anything configured
 * after the first switch is configured where nobody reads it.
 */
final class WorkerBootstrap
{
    /**
     * Take a booted application to the state a request handler expects, once per worker.
     *
     * A second call configures through switched adapters and loses what it configures.
     */
    public static function run(Application $app): void
    {
        set_time_limit(0);

        self::configure($app);
        self::switchToAsync($app);
    }

    /**
     * run() for an application a test boots: a private in-memory SQLite database, Laravel's default for tests, stays
     * off the pool, which cannot take it, and keeps the connection boot opened with everything in it. The test and its
     * requests share one coroutine, so one handle serves them. For the same reason a pool opens one connection ahead,
     * not several, and runs no health check, whose coroutine would outlive every request.
     */
    public static function runForTests(Application $app): void
    {
        $config = $app->make('config');

        if ($config->get('async.db_pool.enabled')) {
            $config->set(['async.db_pool.min' => 1, 'async.db_pool.healthcheck_interval' => 0]);
        }

        self::configure($app, poolMemoryDatabases: false);
        self::switchToAsync($app);
    }

    private static function configure(Application $app, bool $poolMemoryDatabases = true): void
    {
        /* A deferred provider loaded by the first request that asks for its service would
         * register and boot inside that request: its configuration, listeners and the
         * extensions of a per-request service would be that request's alone. Loaded here,
         * it is configuration like any other provider's, and comes first so the pools see
         * the connections it adds. As for every other provider, runningInConsole() is still
         * true here: the server is started by artisan. */
        self::loadDeferredProviders($app);

        // Providers Laravel registers only on an event, and any other an application wants at start.
        foreach ($app->make('config')->get('async.boot_providers', []) as $provider) {
            $app->register($provider);
        }

        self::configureDatabasePool($app, $poolMemoryDatabases);

        // Redis needs the same treatment: one shared connection would let concurrent
        // coroutines interleave commands on a single socket.
        \Spawn\Laravel\Redis\RedisPool::configure($app);

        // And SMTP, where a message is a sequence of commands rather than one round trip,
        // so an interleaving sends one request's body under another's envelope.
        \Spawn\Laravel\Mail\MailPool::configure($app);
    }

    private static function switchToAsync(Application $app): void
    {
        // Adapters first: AsyncRouter registers Route as per-request here, and
        // enableAsyncMode() walks the per-request aliases only once.
        self::completeBoot($app);

        self::reportEloquentOverrides();
        self::reportHttpKernel($app);

        if ($app instanceof AsyncApplication) {
            $app->enableAsyncMode();
        }
    }

    /**
     * Say out loud when any group of Eloquent copies is Laravel's own class instead.
     *
     * A worker without them still serves, and what it serves is one request's rows to another,
     * or a write that got past a guard it should not have — silently, in valid-looking SQL.
     * That is worth a line on stderr at every start.
     */
    private static function reportEloquentOverrides(): void
    {
        if (EloquentOverrides::isInstalled()) {
            return;
        }

        fwrite(STDERR, '[async] Eloquent is not coroutine-safe in this worker: '
            .EloquentOverrides::status()."\n");
    }

    /**
     * Name a kernel of the application's own that keeps the request's start time in itself.
     *
     * Laravel's stock kernel is replaced with one that keeps it per request; a subclass is the
     * application's, and only it can take the trait. Without it, overlapping requests overwrite
     * each other's start and `whenRequestLifecycleIsLongerThan()` handlers go missing.
     */
    private static function reportHttpKernel(Application $app): void
    {
        if (! $app->bound(\Illuminate\Contracts\Http\Kernel::class)) {
            return;
        }

        $kernel = $app->make(\Illuminate\Contracts\Http\Kernel::class);

        if (! $kernel instanceof \Illuminate\Foundation\Http\Kernel
            || in_array(\Spawn\Laravel\Http\Kernel\PerRequestStartTime::class, class_uses_recursive($kernel), true)) {
            return;
        }

        fwrite(STDERR, '[async] '.$kernel::class.' keeps the request start time in itself, and overlapping '
            .'requests overwrite it: add `use \\Spawn\\Laravel\\Http\\Kernel\\PerRequestStartTime;` to it'."\n");
    }

    /**
     * Tell every adapter that registration and boot are over.
     *
     * Each of them behaves like the class it replaces until this call and keeps
     * per-request state in the coroutine context after it, so that what bootstrap
     * configured stays configuration rather than becoming the first request's state.
     */
    private static function completeBoot(Application $app): void
    {
        if ($app->bound('view') && ($view = $app->make('view')) instanceof \Spawn\Laravel\View\AsyncViewFactory) {
            $view->bootCompleted();
        }

        if ($app->bound('blade.compiler')
            && ($blade = $app->make('blade.compiler')) instanceof \Spawn\Laravel\View\AsyncBladeCompiler) {
            $blade->bootCompleted();
        }

        if ($app->bound(\Spatie\Permission\PermissionRegistrar::class)) {
            $registrar = $app->make(\Spatie\Permission\PermissionRegistrar::class);

            if ($registrar instanceof \Spawn\Laravel\Permission\AsyncPermissionRegistrar) {
                $registrar->bootCompleted();
            }
        }

        if ($app->bound(\Inertia\ResponseFactory::class)) {
            $inertia = $app->make(\Inertia\ResponseFactory::class);

            if ($inertia instanceof \Spawn\Laravel\Inertia\AsyncResponseFactory) {
                $inertia->bootCompleted();
            }
        }

        if ($app->bound('translator')
            && ($translator = $app->make('translator')) instanceof \Spawn\Laravel\Translation\AsyncTranslator) {
            $translator->bootCompleted();
        }

        \Spawn\Laravel\Translation\AsyncCarbonTranslator::install();

        if ($app->bound('config') && ($config = $app->make('config')) instanceof \Spawn\Laravel\Config\AsyncConfig) {
            $config->bootCompleted();
        }

        if ($app->bound('events')
            && ($events = $app->make('events')) instanceof \Spawn\Laravel\Events\AsyncDispatcher) {
            $events->bootCompleted();
        }

        if ($app->bound('router') && ($router = $app->make('router')) instanceof \Spawn\Laravel\Routing\AsyncRouter) {
            $router->bootCompleted();
        }

        if (class_exists(\Laravel\Telescope\Telescope::class)
            && method_exists(\Laravel\Telescope\Telescope::class, 'enableAsyncRecording')) {
            \Laravel\Telescope\Telescope::enableAsyncRecording();
        }
    }

    /**
     * Put every database connection behind the PDO pool.
     *
     * Runs before any connection is established, and purges the ones bootstrap opened:
     * a connection created before the options were set is not pooled, and it would go on
     * being handed to coroutine after coroutine. The query duration handlers boot registered
     * on a purged connection move to the one that replaces it.
     */
    /**
     * Register the provider of every deferred service the application has not filled itself.
     *
     * Laravel loads a deferred provider only for a service with no instance yet, so an instance()
     * put in at boot wins over the provider's binding; loading them all would replace it.
     */
    private static function loadDeferredProviders(Application $app): void
    {
        if ($app instanceof \Illuminate\Foundation\Application) {
            $app->setDeferredServices(array_filter(
                $app->getDeferredServices(),
                static fn (string $service): bool => ! $app->resolved($service),
                ARRAY_FILTER_USE_KEY,
            ));
        }

        $app->loadDeferredProviders();
    }

    private static function configureDatabasePool(Application $app, bool $poolMemoryDatabases = true): void
    {
        $config = $app->make('config');
        $pool   = $config->get('async.db_pool', []);

        if (empty($pool['enabled'])) {
            return;
        }

        $poolOptions = PoolAttributes::forPool($pool);
        $unpooled = [];

        foreach ($config->get('database.connections', []) as $name => $connection) {
            // The options still go on: without the pool this connection would be one handle
            // for every coroutine. Named here, so its first query's refusal is not a surprise.
            if (($connection['driver'] ?? null) === 'sqlite' && ($connection['database'] ?? null) === ':memory:') {
                if (! $poolMemoryDatabases) {
                    $unpooled[$name] = true;

                    continue;
                }

                error_log("[async] connection '{$name}' is a private in-memory SQLite database, which the "
                    .'PDO pool cannot take: its first query will throw. A database shared between '
                    ."coroutines is 'file:<name>?mode=memory&cache=shared'");
            }

            $config->set("database.connections.{$name}", self::withPoolOptions(
                $connection,
                $poolOptions + self::initSqlOption($app, $connection)
            ));
        }

        if (! $app->bound('db')) {
            return;
        }

        $db = $app->make('db');
        $purged = array_diff_key($db->getConnections(), $unpooled);

        // By name: purge() without one reaches the default connection alone.
        foreach (array_keys($purged) as $name) {
            $db->purge($name);
        }

        foreach ($purged as $name => $connection) {
            if (method_exists($connection, 'inheritQueryDurationHandlers') && $connection->hasQueryDurationHandlers()) {
                $db->connection($name)->inheritQueryDurationHandlers($connection);
            }
        }
    }

    /**
     * `PDO::ATTR_POOL_INIT_SQL` with the session statements Laravel's connector would run on a
     * new connection, so every pooled connection carries them, not only the one that ran them.
     * Empty when there are none, or the build has no such attribute.
     *
     * @param  array<string, mixed>  $connection  one entry of `database.connections`
     * @return array<int, list<string>>
     */
    private static function initSqlOption(Application $app, array $connection): array
    {
        $attribute = PoolAttributes::initSql();

        if ($attribute === null || ! $app->bound('db.factory')) {
            return [];
        }

        // Computed from the top-level settings; read and write entries that set their own
        // timezone or the like get the top-level ones on every connection but the first.
        $statements = PoolInitSql::forConnection($app->make('db.factory'), $connection);

        if ($statements === []) {
            return [];
        }

        // The application's own init statements go first, Laravel's after them.
        $own = $connection['options'][$attribute] ?? [];

        return [$attribute => array_values(array_merge((array) $own, $statements))];
    }

    /**
     * The connection's options with the pool's added, and those of each read, write and direct entry that
     * names options of its own: Laravel merges such an entry over the connection with array_merge(), so its
     * options replace the connection's. An entry is a map, or a list Laravel picks one of at random.
     *
     * @param  array<string, mixed>  $connection
     * @param  array<int, mixed>  $poolOptions
     * @return array<string, mixed>
     */
    private static function withPoolOptions(array $connection, array $poolOptions): array
    {
        $connection['options'] = array_replace($connection['options'] ?? [], $poolOptions);

        foreach (['read', 'write', 'direct'] as $type) {
            if (! is_array($connection[$type] ?? null)) {
                continue;
            }

            $entries = isset($connection[$type][0]) ? $connection[$type] : [$connection[$type]];

            foreach ($entries as $index => $entry) {
                if (is_array($entry) && array_key_exists('options', $entry)) {
                    $entries[$index]['options'] = array_replace((array) $entry['options'], $poolOptions);
                }
            }

            $connection[$type] = isset($connection[$type][0]) ? $entries : $entries[0];
        }

        return $connection;
    }
}
