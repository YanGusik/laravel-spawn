<?php

namespace Spawn\Laravel;

use Illuminate\Support\ServiceProvider;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\SsrState;
use Spawn\Laravel\Console\AuditCapturesCommand;
use Spawn\Laravel\Console\FrankenServeCommand;
use Spawn\Laravel\Console\DevServeCommand;
use Spawn\Laravel\Console\TrueAsyncServeCommand;
use Spawn\Laravel\Server\ServerMetrics;

class AsyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerConfigAdapter();
        $this->registerCacheAdapter();
        $this->registerQueueAdapter();
        $this->registerPasswordAdapter();
        $this->registerEventDispatcherAdapter();
        $this->registerRouterAdapter();
        $this->registerHttpKernelAdapter();
        $this->registerUrlGeneratorAdapter();
        $this->registerTranslatorAdapter();
        $this->registerSessionAdapter();
        $this->registerAuthAdapter();
        $this->registerDatabaseAdapter();
        $this->registerTransactionsManagerAdapter();
        $this->registerExceptionAdapter();
        $this->registerPermissionAdapter();
        $this->registerInertiaAdapter();
        $this->registerSocialiteAdapter();
        $this->registerDebugbarAdapter();
        $this->registerMcpAdapter();
        $this->registerSentryAdapter();
        $this->registerViewAdapter();
        $this->registerBladeCompilerAdapter();
        $this->registerViteAdapter();
        $this->registerLogContextAdapter();
        $this->registerLogAdapter();
        $this->registerHttpClientAdapter();
        $this->registerProcessAdapter();
        $this->registerNotificationAdapter();
        $this->registerThrottleAdapter();
        $this->registerTrustedProxiesAdapter();
        $this->registerTelescopeAdapter();

        // One object per worker; the server it reports for is thread-local to that worker.
        $this->app->singleton(ServerMetrics::class);

        $this->mergeConfigFrom(__DIR__ . '/../config/async.php', 'async');

        $this->commands([
            AuditCapturesCommand::class,
            DevServeCommand::class,
            FrankenServeCommand::class,
            TrueAsyncServeCommand::class,
        ]);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/async.php' => config_path('async.php'),
        ], 'async-config');

        $prepend = static function ($kernel): void {
            if (method_exists($kernel, 'prependMiddleware')) {
                $kernel->prependMiddleware(\Spawn\Laravel\Http\Middleware\RestorePerRequestFacades::class);
            }
        };

        // afterResolving rather than a resolve here: an artisan process has no reason to
        // build the HTTP kernel, and the servers build it on their first request.
        $this->app->afterResolving(\Illuminate\Contracts\Http\Kernel::class, $prepend);

        // The callback fires on a build, and the container answers a resolved singleton
        // without building one. register() forgets a kernel resolved before this provider,
        // but a provider registered after it can resolve one in its own register(), which
        // is over before any boot() runs. prependMiddleware() ignores a repeat, so a kernel
        // both paths reach gets the middleware once.
        if ($this->app->resolved(\Illuminate\Contracts\Http\Kernel::class)) {
            $prepend($this->app->make(\Illuminate\Contracts\Http\Kernel::class));
        }
    }

    private function registerSentryAdapter(): void
    {
        if (! interface_exists(\Sentry\State\RuntimeContextStorageInterface::class)
            || ! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // Before any request starts a context: Sentry discards the active one when this changes.
        \Sentry\SentrySdk::setRuntimeContextStorage(new \Spawn\Laravel\Sentry\RequestRuntimeContextStorage());

        // The container's hub is the one boot built, which every request's hub is cloned from; the
        // Facade, a type-hinted HubInterface and the log channel reach the request's through the adapter.
        // sentry-laravel hands its own hub to SentrySdk inside the factory, before this runs.
        $this->app->extend(\Sentry\State\HubInterface::class, static fn () => \Sentry\State\HubAdapter::getInstance());

        // sentry-laravel subscribes its listeners in boot(), so they are all there once the app has booted.
        $this->app->booted(static function ($app): void {
            if ($app['events'] instanceof \Illuminate\Events\Dispatcher) {
                \Spawn\Laravel\Sentry\PerRequestListeners::wrap($app['events']);
            }
        });

        if (class_exists(\Sentry\Laravel\Tracing\Middleware::class)) {
            // The transaction and spans of the request it started.
            $this->app->scopedSingleton(
                \Sentry\Laravel\Tracing\Middleware::class,
                fn ($app) => new \Sentry\Laravel\Tracing\Middleware(
                    ($app['config']->get('sentry.tracing.continue_after_response') ?? true) === true,
                ),
            );
            $this->app->scopedSingleton(
                \Sentry\Laravel\Tracing\TransactionFinisher::class,
                fn ($app) => $app->build(\Sentry\Laravel\Tracing\TransactionFinisher::class),
            );
        }
    }

    private function registerMcpAdapter(): void
    {
        if (! class_exists(\Laravel\Mcp\Client\ClientManager::class)
            || ! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // The manager keeps the clients it connected, and the terminating callback of laravel/mcp
        // disconnects them at the end of each request: one manager per request, as under php-fpm.
        $this->app->scopedSingleton(
            \Laravel\Mcp\Client\ClientManager::class,
            static fn () => new \Laravel\Mcp\Client\ClientManager(),
        );

        // Mcp::registerClient() in a provider's boot() registers on the boot-time manager. Its
        // factories are configuration; its connected clients are one request's sessions.
        $this->app->scopedSeeder(
            \Laravel\Mcp\Client\ClientManager::class,
            static function (object $manager, object $bootManager): void {
                (function (object $bootManager): void {
                    $this->factories = $bootManager->factories + $this->factories;
                })->call($manager, $bootManager);
            },
        );
    }

    private function registerDebugbarAdapter(): void
    {
        if (! class_exists(\Fruitcake\LaravelDebugbar\LaravelDebugbar::class)) {
            return;
        }

        // Serve Debugbar from a context-aware subclass: one shared instance,
        // per-coroutine request state. extend() runs at resolve time, so it wins
        // regardless of provider registration order.
        $this->app->extend(
            \Fruitcake\LaravelDebugbar\LaravelDebugbar::class,
            fn ($debugbar, $app) => new \Spawn\Laravel\Debugbar\AsyncDebugbar($app, $app['request']),
        );
    }

    private function registerAuthAdapter(): void
    {
        // Bootstrap has to configure our subclass, not the stock manager: an
        // application registers its guards on the object (Auth::extend(),
        // Auth::viaRequest()), and only the subclass can tell a coroutine what
        // those registrations were.
        $this->app->singleton('auth', fn ($app) => new \Spawn\Laravel\Auth\AsyncAuthManager($app));

        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->scopedSeeder('auth', function (object $coroutineManager, object $bootManager): void {
            if ($coroutineManager instanceof \Illuminate\Auth\AuthManager
                && $bootManager instanceof \Illuminate\Auth\AuthManager) {
                \Spawn\Laravel\Auth\AsyncAuthManager::seedInto($coroutineManager, $bootManager);
            }
        });
    }

    private function registerPermissionAdapter(): void
    {
        if (! class_exists(\Spatie\Permission\PermissionRegistrar::class)) {
            return;
        }

        // spatie binds its registrar in boot(), after every provider's register().
        $this->adaptExactly(
            \Spatie\Permission\PermissionRegistrar::class,
            \Spatie\Permission\PermissionRegistrar::class,
            \Spawn\Laravel\Permission\AsyncPermissionRegistrar::class,
            fn ($stock, $app) => new \Spawn\Laravel\Permission\AsyncPermissionRegistrar($app['cache']),
        );
    }

    /**
     * Swap a package's service for its adapter when the container builds it, if it is exactly the
     * package's own class.
     *
     * An extender, not a binding: it outlives the package's own singleton() whenever that runs,
     * after this provider or in its boot(), and it never runs for a package the application
     * does not register, so a class in vendor/ alone binds nothing. A subclass or decorator of
     * the application's is left as it is, and said so: replacing it would drop its behaviour.
     *
     * @param  class-string  $stock  the class the package builds
     * @param  class-string  $adapter
     * @param  \Closure(object, \Illuminate\Contracts\Foundation\Application): object  $adapt
     */
    private function adaptExactly(string $abstract, string $stock, string $adapter, \Closure $adapt): void
    {
        if ($this->app->resolved($abstract)) {
            error_log("[async] {$abstract} was resolved before the package's adapter was registered: "
                ."what already holds it keeps the shared {$stock}");

            // A facade that resolved it would go on answering with the replaced object.
            \Spawn\Laravel\Foundation\FacadeCache::forget($abstract);
        }

        $this->app->extend($abstract, static function (object $service, $app) use ($abstract, $stock, $adapter, $adapt) {
            if ($service::class === $stock) {
                return $adapt($service, $app);
            }

            if (! $service instanceof $adapter) {
                error_log("[async] {$abstract} is ".$service::class.", not {$stock}: it is left as it is, "
                    .'and its state is shared by every request of the worker');
            }

            return $service;
        });
    }

    private function registerInertiaAdapter(): void
    {
        if (! class_exists(\Inertia\ResponseFactory::class)) {
            return;
        }

        $this->app->scopedSingleton(
            SsrState::class,
            fn ($app) => new SsrState(),
        );

        // Inertia::disableSsr(), withoutSsr() and configureSsrRequestUsing() write to the gateway,
        // and Inertia's middleware adds its excluded paths on every request. Each request gets a
        // copy of what boot configured, else of what the application's own binding builds.
        if (class_exists(HttpGateway::class)) {
            $this->app->scopedSingleton(HttpGateway::class, static function ($app): object {
                $prototype = method_exists($app, 'scopedPrototype') ? $app->scopedPrototype(HttpGateway::class) : null;

                if ($prototype !== null) {
                    return clone $prototype;
                }

                $concrete = $app->getBindings()[HttpGateway::class]['concrete'] ?? null;

                $gateway = $concrete instanceof \Closure ? $concrete($app, []) : new HttpGateway();

                // The binding may answer with an object the worker keeps.
                return clone $gateway;
            });
        }

        // Inertia's provider binds the factory in its register(), which may come after this one.
        $this->adaptExactly(
            \Inertia\ResponseFactory::class,
            \Inertia\ResponseFactory::class,
            \Spawn\Laravel\Inertia\AsyncResponseFactory::class,
            fn ($stock, $app) => $app->build(\Spawn\Laravel\Inertia\AsyncResponseFactory::class)->adopt($stock),
        );
    }

    private function registerConfigAdapter(): void
    {
        // Replace the config repository with our async-safe version.
        // Must happen in register() before other providers read config.
        $original = $this->app['config'];
        $async = new \Spawn\Laravel\Config\AsyncConfig($original->all());
        $this->app->instance('config', $async);
    }

    /**
     * Give the array cache driver per-request storage, and the database one the connections of the
     * current request. CacheManager is a singleton: its array store keeps values in one process-wide
     * array otherwise, and its database store the connections of the request that first used it. An
     * application's own driver, or its own store class behind a driver, is left as it is.
     */
    private function registerCacheAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $adapt = function ($manager): void {
            if (! $manager instanceof \Illuminate\Cache\CacheManager) {
                return;
            }

            $custom = (fn (): array => $this->customCreators)->call($manager);

            if (! isset($custom['array'])) {
                $manager->extend('array', function ($app, array $config) {
                    return $this->repository(
                        new \Spawn\Laravel\Cache\AsyncArrayStore(
                            $config['serialize'] ?? false,
                            $this->getSerializableClasses($config),
                        ),
                        $config,
                    );
                });
            }

            if (! isset($custom['database'])) {
                $manager->extend('database', function ($app, array $config) {
                    $repository = $this->createDatabaseDriver($config);
                    $store = $repository->getStore();

                    return $store::class === \Illuminate\Cache\DatabaseStore::class
                        ? $repository->setStore(\Spawn\Laravel\Cache\AsyncDatabaseStore::from($store, $app, $config))
                        : $repository;
                });
            }
        };

        $this->app->afterResolving('cache', $adapt);

        if ($this->app->resolved('cache')) {
            $adapt($this->app->make('cache'));
        }
    }

    /**
     * Give the database queue and the repository of job batches, which the worker shares, the connection of the
     * current request.
     */
    private function registerQueueAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $app = $this->app;

        $adapt = static function ($manager) use ($app): void {
            if (! $manager instanceof \Illuminate\Queue\QueueManager) {
                return;
            }

            $connector = (fn (): ?\Closure => $this->connectors['database'] ?? null)->call($manager);

            if ($connector !== null) {
                $manager->addConnector(
                    'database',
                    static fn () => new \Spawn\Laravel\Queue\AsyncDatabaseConnector($connector(), $app),
                );
            }
        };

        $app->afterResolving('queue', $adapt);

        if ($app->resolved('queue')) {
            $adapt($app->make('queue'));
        }

        $this->adaptExactly(
            \Illuminate\Bus\DatabaseBatchRepository::class,
            \Illuminate\Bus\DatabaseBatchRepository::class,
            \Spawn\Laravel\Bus\AsyncDatabaseBatchRepository::class,
            \Spawn\Laravel\Bus\AsyncDatabaseBatchRepository::from(...),
        );
    }

    /**
     * One password broker manager per request, from whatever binding there is. A broker keeps the connection of its
     * tokens and the user provider of the request's auth manager. A manager of the application's own stays.
     */
    private function registerPasswordAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->perRequest('auth.password');

        $this->app->extend('auth.password', static fn ($manager, $app) =>
            $manager::class === \Illuminate\Auth\Passwords\PasswordBrokerManager::class
                ? new \Spawn\Laravel\Auth\AsyncPasswordBrokerManager($app)
                : $manager);

        $this->app->scopedSeeder('auth.password', static function (object $manager, object $boot): void {
            if ($manager instanceof \Spawn\Laravel\Auth\AsyncPasswordBrokerManager
                && $boot instanceof \Spawn\Laravel\Auth\AsyncPasswordBrokerManager) {
                $manager->adopt($boot);
            }
        });
    }

    private function registerSocialiteAdapter(): void
    {
        if (! class_exists(\Laravel\Socialite\SocialiteManager::class)) {
            return;
        }

        // SocialiteManager caches drivers with stale request state.
        // Scoped singleton gives each coroutine a fresh manager.
        if ($this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            $this->app->scopedSingleton(
                \Laravel\Socialite\Contracts\Factory::class,
                fn ($app) => new \Laravel\Socialite\SocialiteManager($app),
            );

            // Socialite::extend('gitlab', ...) in a provider's boot() is the documented
            // way to add a provider it does not ship with.
            $this->app->scopedSeeder(
                \Laravel\Socialite\Contracts\Factory::class,
                \Spawn\Laravel\Foundation\ManagerRegistrations::seed(...),
            );
        }
    }

    private function registerEventDispatcherAdapter(): void
    {
        // The dispatcher is in use long before this provider: Laravel's own providers and any registered earlier listen
        // on it, and the console kernel keeps it. An extender rather than a new binding, so that the callbacks of
        // resolving('events') do not run for it a second time.
        $this->app->extend('events', static function ($events, $app) {
            if ($events instanceof \Spawn\Laravel\Events\AsyncDispatcher || ! $events instanceof \Illuminate\Events\Dispatcher) {
                return $events;
            }

            \Spawn\Laravel\Foundation\FacadeCache::forget('events');

            return (new \Spawn\Laravel\Events\AsyncDispatcher($app))->adopt($events);
        });

        // DatabaseServiceProvider::boot() calls Model::setEventDispatcher($app['events'])
        // which runs before our register() binds AsyncDispatcher — but since we're now
        // in register(), the binding is set first. However, if 'events' was already
        // resolved and cached by something else, Model may still get the old instance.
        // We fix this by updating Model after all providers have booted.
        $this->app->booted(function ($app) {
            if (class_exists(\Illuminate\Database\Eloquent\Model::class)) {
                \Illuminate\Database\Eloquent\Model::setEventDispatcher($app->make('events'));
            }
        });
    }


    private function registerDatabaseAdapter(): void
    {
        // Replace the stock Connection subclasses with async-safe versions that
        // store the $transactions counter in coroutine_context() instead of on the
        // shared Connection instance.
        //
        // PDO Pool gives each coroutine its own physical PDO connection, but
        // DatabaseManager caches one Connection object per connection name. Without
        // this fix, concurrent beginTransaction() calls see each other's counter:
        // coroutine B increments an already-1 counter → createSavepoint() on a PDO
        // that never received BEGIN → wrong behavior on all drivers.
        //
        // Connection::resolverFor() is the official Laravel extension point;
        // ConnectionFactory::createConnection() checks it before its switch/match.
        \Illuminate\Database\Connection::resolverFor(
            'mysql',
            fn($pdo, $db, $prefix, $config) => new \Spawn\Laravel\Database\AsyncMySqlConnection($pdo, $db, $prefix, $config),
        );

        \Illuminate\Database\Connection::resolverFor(
            'mariadb',
            fn($pdo, $db, $prefix, $config) => new \Spawn\Laravel\Database\AsyncMariaDbConnection($pdo, $db, $prefix, $config),
        );

        \Illuminate\Database\Connection::resolverFor(
            'pgsql',
            fn($pdo, $db, $prefix, $config) => new \Spawn\Laravel\Database\AsyncPgsqlConnection($pdo, $db, $prefix, $config),
        );

        \Illuminate\Database\Connection::resolverFor(
            'sqlite',
            fn($pdo, $db, $prefix, $config) => new \Spawn\Laravel\Database\AsyncSqliteConnection($pdo, $db, $prefix, $config),
        );

        \Illuminate\Database\Connection::resolverFor(
            'sqlsrv',
            fn($pdo, $db, $prefix, $config) => new \Spawn\Laravel\Database\AsyncSqlServerConnection($pdo, $db, $prefix, $config),
        );

        // A manager of the application's own stays.
        if ($this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            $this->app->extend('db', static function ($db, $app) {
                if ($db::class !== \Illuminate\Database\DatabaseManager::class) {
                    return $db;
                }

                // A provider before this one may have used the facade, which would go on answering with $db.
                \Spawn\Laravel\Foundation\FacadeCache::forget('db');

                return (new \Spawn\Laravel\Database\AsyncDatabaseManager($app, $app['db.factory']))->adopt($db);
            });
        }
    }

    /**
     * DatabaseServiceProvider is an Illuminate provider, and the application registers those
     * before any package's, so a plain singleton() here replaces its `db.transactions` for
     * good. No connection holds the replaced object: a connection is configured on first use,
     * and every register() is over before the first boot(). What the replacement changes is
     * in {@see \Spawn\Laravel\Database\AsyncDatabaseTransactionsManager}.
     */
    private function registerTransactionsManagerAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->singleton(
            'db.transactions',
            fn () => new \Spawn\Laravel\Database\AsyncDatabaseTransactionsManager(),
        );
    }

    /**
     * Keep the server's client-abort cancellation out of the application's error log and
     * error reporter: Laravel's HTTP kernel catches every Throwable, including 499.
     */
    private function registerExceptionAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $filter = static function ($handler): void {
            // Collision, a dev package of Laravel's skeleton, registers first and wraps the application's
            // handler in one that has no dontReportWhen().
            if ($handler instanceof \NunoMaduro\Collision\Adapters\Laravel\ExceptionHandler) {
                $handler = (fn (): mixed => $this->appExceptionHandler ?? null)->call($handler);
            }

            if (is_object($handler) && method_exists($handler, 'dontReportWhen')) {
                $handler->dontReportWhen(
                    static fn (\Throwable $e): bool => \Spawn\Laravel\Server\ClientAbort::is($e)
                );
            }
        };

        $this->app->afterResolving(\Illuminate\Contracts\Debug\ExceptionHandler::class, $filter);

        if ($this->app->resolved(\Illuminate\Contracts\Debug\ExceptionHandler::class)) {
            $filter($this->app->make(\Illuminate\Contracts\Debug\ExceptionHandler::class));
        }
    }

    private function registerSessionAdapter(): void
    {
        // Replace the database session handler with an async-safe version that uses
        // upsert instead of INSERT + catch + UPDATE.
        //
        // In async environments the response is sent before terminate() runs.
        // If the client immediately retries with the same cookie, two coroutines can
        // race to INSERT the same session ID → duplicate key warnings in stock handler.
        // Upsert is atomic, so no race is possible regardless of concurrency.
        $this->app->afterResolving('session', function ($manager) {
            $manager->extend('database', function ($app) {
                $table    = $app['config']['session.table'];
                $lifetime = $app['config']['session.lifetime'];
                $conn     = $app['db']->connection($app['config']['session.connection'] ?? null);

                return new \Spawn\Laravel\Session\AsyncDatabaseSessionHandler($conn, $table, $lifetime, $app);
            });
        });

        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // StartSession is a singleton that takes the manager in its constructor, so the
        // first coroutine through the pipeline would decide whose session every later
        // request reads and writes — including which session cookie it leaves with.
        $this->app->scoped(
            \Illuminate\Session\Middleware\StartSession::class,
            fn ($app) => new \Illuminate\Session\Middleware\StartSession(
                $app->make(\Illuminate\Session\SessionManager::class),
                fn () => $app->make(\Illuminate\Contracts\Cache\Factory::class),
            ),
        );

        // A custom session handler is registered on the manager during boot
        // (Session::extend('mongo', ...)), so a coroutine building its own manager
        // would report the driver as unsupported.
        $this->app->scopedSeeder('session', \Spawn\Laravel\Foundation\ManagerRegistrations::seed(...));
    }

    private function registerTelescopeAdapter(): void
    {
        if (! \Composer\InstalledVersions::isInstalled('laravel/telescope')) {
            return;
        }

        if (class_exists(\Laravel\Telescope\Telescope::class, autoload: false)) {
            return;
        }

        spl_autoload_register(function (string $class): void {
            if ($class !== 'Laravel\\Telescope\\Telescope') {
                return;
            }

            $copy = \Spawn\Laravel\Telescope\TelescopeOverride::file(self::installedTelescopeFile());

            if ($copy === null) {
                // Composer's loader, next in line, loads Telescope's own class.
                error_log('[async] Telescope recording is shared between coroutines in this worker: no copy '
                    .'of this Telescope release is in the package; run bin/refresh-telescope-override.php');

                return;
            }

            require $copy;
            // Enable per-coroutine recording immediately so that
            // Telescope::start() (called during boot) knows to skip
            // the handlingApprovedRequest() check that requires $app['request'].
            \Laravel\Telescope\Telescope::enableAsyncRecording();
        }, prepend: true);
    }

    /**
     * Where Composer would load Laravel\\Telescope\\Telescope from, or null when no registered
     * loader knows.
     */
    private static function installedTelescopeFile(): ?string
    {
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            $file = $loader->findFile('Laravel\\Telescope\\Telescope');

            if (is_string($file)) {
                return $file;
            }
        }

        return null;
    }

    private function registerRouterAdapter(): void
    {
        $this->app->singleton('router', function ($app) {
            return new \Spawn\Laravel\Routing\AsyncRouter($app['events'], $app);
        });

        // The kernel holds the router it was built with, so one resolved before this
        // provider ran is holding the stock one. Forgetting it is also what lets the
        // afterResolving() hook in boot() fire at all: a callback registered for an
        // already-resolved singleton never runs, and public/index.php resolves the kernel
        // before bootstrapping. RestorePerRequestFacades depends on that.
        if ($this->app->resolved(\Illuminate\Contracts\Http\Kernel::class)) {
            $this->app->forgetInstance(\Illuminate\Contracts\Http\Kernel::class);
        }
    }

    /**
     * Keep the HTTP kernel's request start time per request.
     *
     * An extender rather than a new binding: applications register the kernel as a class name
     * the container wraps in a closure, so which class it is shows only once it is built.
     * Laravel's stock kernel is replaced by AsyncHttpKernel; a kernel of the application's own
     * that uses PerRequestStartTime is switched over; any other is left as it is, and the
     * worker says so at start-up. Extenders run before afterResolving callbacks, so
     * withMiddleware(), Inertia and this provider's own hook configure the kernel that serves.
     */
    private function registerHttpKernelAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->extend(\Illuminate\Contracts\Http\Kernel::class, static function ($kernel, $app) {
            if ($kernel::class === \Illuminate\Foundation\Http\Kernel::class) {
                return new \Spawn\Laravel\Http\Kernel\AsyncHttpKernel($app, $app['router']);
            }

            if (in_array(\Spawn\Laravel\Http\Kernel\PerRequestStartTime::class, class_uses_recursive($kernel), true)) {
                $kernel->keepRequestStartPerRequest();
            }

            return $kernel;
        });
    }

    private function registerUrlGeneratorAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // The stock generator is one object kept in step with the current request through
        // rebinding('request'), so under concurrency every request overwrites the request,
        // the cached root and the cached scheme that all the others are reading. Built per
        // request there is nothing to keep in step: it is constructed with the request it
        // belongs to, and no rebinding moves it onto another.
        // The stock factory publishes the collection so that rebinding('routes') has
        // something to rebind. Published at boot: inside a request instance() would keep it
        // in that request. Router::setRoutes() republishes a collection loaded from the cache.
        $this->app->booted(function ($app) {
            if (! $app->bound('routes')) {
                $app->instance('routes', $app['router']->getRoutes());
            }
        });

        $this->app->scopedSingleton('url', function ($app) {
            $routes = $app['router']->getRoutes();

            $prototype = $app->scopedPrototype('url');

            // A provider's boot() configures the generator through setters —
            // URL::forceScheme('https'), forceRootUrl(), defaults(), formatHostUsing() —
            // and all of it is instance state a fresh object would not have. Behind a TLS
            // proxy the loss is silent and total: every route() and asset() comes out
            // http. setRequest() is what the framework itself calls to move a generator
            // onto a request, and it clears exactly the two cached strings that are
            // request state.
            if ($prototype instanceof \Illuminate\Routing\UrlGenerator) {
                $url = clone $prototype;
                $url->setRoutes($routes);
                $url->setRequest($app->make('request'));

                return $url;
            }

            return new \Illuminate\Routing\UrlGenerator(
                $routes,
                $app->make('request'),
                $app->make('config')->get('app.asset_url'),
            );
        });

        // The response factory takes the redirector in its constructor, so a shared one
        // flashes through the redirector of whichever request built it — the same defect
        // one level up. It carries no state of its own, so a fresh one per request costs
        // an allocation.
        $this->app->scopedSingleton(
            \Illuminate\Contracts\Routing\ResponseFactory::class,
            fn ($app) => new \Illuminate\Routing\ResponseFactory(
                $app[\Illuminate\Contracts\View\Factory::class],
                $app['redirect'],
            ),
        );
    }

    private function registerViewAdapter(): void
    {
        // Replace the stock View Factory with our async-safe version, from the one
        // ViewServiceProvider builds: an extender, since an application's own subclass of
        // that provider registers after this one, and an application without it has no view.
        //
        // One factory per worker, deliberately: templates receive it as $__env,
        // Component::$factory caches it in a static, and MailManager and Markdown keep it
        // in their constructors. What is per-request is the state it writes — see
        // AsyncViewFactory.
        $this->adaptExactly(
            'view',
            \Illuminate\View\Factory::class,
            \Spawn\Laravel\View\AsyncViewFactory::class,
            static function (\Illuminate\View\Factory $stock, $app): \Spawn\Laravel\View\AsyncViewFactory {
                $finder = $stock->getFinder();

                if ($finder::class === \Illuminate\View\FileViewFinder::class) {
                    $finder = new \Spawn\Laravel\View\AsyncViewFinder($finder);
                } else {
                    error_log('[async] the view finder is '.$finder::class.', not '.\Illuminate\View\FileViewFinder::class
                        .': it is left as it is, and a namespace one request replaces is replaced for all of them');
                }

                $factory = new \Spawn\Laravel\View\AsyncViewFactory(
                    $stock->getEngineResolver(),
                    $finder,
                    $stock->getDispatcher(),
                );

                $factory->setContainer($app);

                // Composers and creators live on the dispatcher, namespaces and hints on the finder.
                foreach ($stock->getShared() as $key => $value) {
                    if ($key !== '__env') {
                        $factory->share($key, $value);
                    }
                }

                // addExtension() puts each one first, so the last added is the first tried.
                foreach (array_reverse($stock->getExtensions(), true) as $extension => $engine) {
                    $factory->addExtension($extension, $engine);
                }

                return $factory;
            },
        );
    }

    private function registerBladeCompilerAdapter(): void
    {
        $this->adaptExactly(
            'blade.compiler',
            \Illuminate\View\Compilers\BladeCompiler::class,
            \Spawn\Laravel\View\AsyncBladeCompiler::class,
            static fn (\Illuminate\View\Compilers\BladeCompiler $stock) => new \Spawn\Laravel\View\AsyncBladeCompiler($stock),
        );
    }

    private function registerLogContextAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // ContextServiceProvider registers the repository with Laravel's own scoped(),
        // so the container already gives every request one of its own. What a request
        // does not get is what bootstrap put there — a deployment id, a worker name —
        // because a fresh repository starts empty. Copying it in makes the boot-time
        // context the baseline every request starts from, which is what it is under
        // php-fpm, where bootstrap runs inside the request.
        $this->app->scopedSeeder(
            \Illuminate\Log\Context\Repository::class,
            fn ($fresh, $prototype) => $fresh->add($prototype->all())->addHidden($prototype->allHidden()),
        );
    }

    /**
     * LogServiceProvider is registered from Application::__construct and is not deferred, so
     * a plain singleton() here replaces its binding for good — no extend() dance of the kind
     * the translator needs. What the replacement changes is in {@see AsyncLogManager}.
     *
     * A provider registered earlier may have used the log already, as sentry-laravel does to add
     * its channels. Those drivers move to the replacement, and the facade lets go of the manager
     * it resolved, which would otherwise answer it for the life of the worker.
     */
    private function registerLogAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $resolved = $this->app->resolved('log') ? $this->app->make('log') : null;

        $this->app->singleton('log', fn ($app) => new \Spawn\Laravel\Log\AsyncLogManager($app));

        if ($resolved instanceof \Illuminate\Log\LogManager) {
            $this->app->make('log')->adopt($resolved);
            \Spawn\Laravel\Foundation\FacadeCache::forget('log');
        }
    }

    /**
     * One HTTP client factory per worker, whose stubs and recordings belong to the request
     * that installed them.
     *
     * Laravel registers no binding for the factory, and AsyncApplication::shareFacadeRoots()
     * makes one so that global middleware survives facade caching being off. Binding it here
     * decides which class that singleton is; shareFacadeRoots() leaves an alias the container
     * already knows alone.
     */
    private function registerHttpClientAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->singleton(
            \Illuminate\Http\Client\Factory::class,
            fn ($app) => new \Spawn\Laravel\Http\Client\AsyncHttpFactory($app['events']),
        );
    }

    /**
     * One process factory per worker, whose fakes and recordings belong to the request that
     * installed them.
     *
     * Laravel registers no binding for the factory, and AsyncApplication::shareFacadeRoots()
     * makes one so that a boot-time stray guard survives facade caching being off. Binding it
     * here decides which class that singleton is; shareFacadeRoots() leaves an alias the
     * container already knows alone.
     */
    private function registerProcessAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->app->singleton(
            \Illuminate\Process\Factory::class,
            \Spawn\Laravel\Process\AsyncProcessFactory::class,
        );
    }

    private function registerNotificationAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        $this->adaptExactly(
            \Illuminate\Notifications\ChannelManager::class,
            \Illuminate\Notifications\ChannelManager::class,
            \Spawn\Laravel\Notifications\AsyncChannelManager::class,
            static fn (\Illuminate\Notifications\ChannelManager $stock, $app) =>
                (new \Spawn\Laravel\Notifications\AsyncChannelManager($app))->adopt($stock),
        );
    }

    /**
     * Answer the `throttle` middleware with the one that charges before it decides.
     *
     * The alias resolves the framework class through the container, so a binding here
     * reaches every route that names `throttle`, and an application that binds its own
     * throttle keeps it — the container answers the last binding. `RateLimiter::attempt()` is the
     * same decision made by hand, and goes with it.
     */
    private function registerThrottleAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        if (! $this->app->make('config')->get('async.atomic_throttle', true)) {
            return;
        }

        $this->app->bind(
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Spawn\Laravel\Http\Middleware\AtomicThrottleRequests::class,
        );

        $this->adaptExactly(
            \Illuminate\Cache\RateLimiter::class,
            \Illuminate\Cache\RateLimiter::class,
            \Spawn\Laravel\Cache\AtomicRateLimiter::class,
            static fn (\Illuminate\Cache\RateLimiter $stock) => new \Spawn\Laravel\Cache\AtomicRateLimiter($stock),
        );
    }

    /**
     * Keep the proxies a request trusts its own, for TrustProxies and every subclass of it.
     *
     * The extender is added when a class is first resolved, which is when the container knows its name:
     * extend() takes no subclasses, beforeResolving() does.
     */
    private function registerTrustedProxiesAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication
            || ! function_exists('Async\\request_context')) {
            return;
        }

        $extended = [];

        $this->app->beforeResolving(
            \Illuminate\Http\Middleware\TrustProxies::class,
            static function (string $abstract, array $parameters, $app) use (&$extended): void {
                if (isset($extended[$abstract])) {
                    return;
                }

                $extended[$abstract] = true;

                $app->extend($abstract, static fn (object $middleware): object => $middleware instanceof \Illuminate\Http\Middleware\TrustProxies
                    ? new \Spawn\Laravel\Http\Middleware\PerRequestTrustedProxies($middleware)
                    : $middleware);
            },
        );
    }

    private function registerViteAdapter(): void
    {
        if (! $this->app instanceof \Spawn\Laravel\Foundation\AsyncApplication) {
            return;
        }

        // Vite is one object holding two pieces of request state. The CSP nonce, which a
        // middleware sets per request: shared, a page goes out carrying another request's
        // nonce, and under CSP the browser blocks every script on it — a blank page and
        // nothing in the log. And the preloaded assets, appended while rendering and read
        // back by AddLinkHeadersForPreloadedAssets: shared, the Link: rel=preload header
        // grows on every response for ever, including JSON that rendered nothing.
        //
        // Everything else on the object is configuration, set once at boot through
        // useBuildDirectory(), useHotFile() and the tag attribute resolvers. Cloning the
        // boot-time object carries all of it; flush() empties the assets, and the nonce
        // is whatever boot left, which is normally none.
        $this->app->scopedSingleton(\Illuminate\Foundation\Vite::class, function ($app) {
            $prototype = $app->scopedPrototype(\Illuminate\Foundation\Vite::class);

            if (! $prototype instanceof \Illuminate\Foundation\Vite) {
                return new \Illuminate\Foundation\Vite();
            }

            $vite = clone $prototype;
            $vite->flush();

            return $vite;
        });
    }

    private function registerTranslatorAdapter(): void
    {
        // TranslationServiceProvider is a deferred provider. The naive fix of
        // calling loadDeferredProvider() + singleton() only works when the deferred
        // map is already populated — but ProviderRepository registers eager providers
        // BEFORE calling addDeferredServices(), so the deferred map is empty during
        // our register() and loadDeferredProvider() silently does nothing. Later,
        // addDeferredServices() fills the map, and the first make('translator') call
        // triggers the deferred load which overwrites our singleton().
        //
        // Solution: use extend() instead of singleton(). Extenders are stored in a
        // separate array from bindings — they survive any singleton() rebinding by
        // the deferred provider and wrap whatever factory it registers.
        $this->app->extend('translator', function ($translator, $app) {
            $loader = $app['translation.loader'];
            $locale = $app->getLocale();

            $trans = new \Spawn\Laravel\Translation\AsyncTranslator($loader, $locale);
            $trans->setFallback($app->getFallbackLocale());

            return $trans;
        });
    }
}
