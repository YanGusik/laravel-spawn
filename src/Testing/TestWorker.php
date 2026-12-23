<?php

namespace Spawn\Laravel\Testing;

use Async\Context;
use Async\Coroutine;
use Async\OperationCanceledException;
use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Database\Connection;
use Illuminate\Events\NullDispatcher;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use LogicException;
use ReflectionObject;
use ReflectionProperty;
use Spatie\Permission\PermissionRegistrar;
use Spawn\Laravel\Auth\AsyncAuthManager;
use Spawn\Laravel\Cache\AsyncArrayStore;
use Spawn\Laravel\Config\AsyncConfig;
use Spawn\Laravel\Database\TransactionSweep;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\FacadeCache;
use Spawn\Laravel\Foundation\ManagerRegistrations;
use Spawn\Laravel\Foundation\RequestContext;
use Spawn\Laravel\Foundation\ScopedService;
use Spawn\Laravel\Foundation\WorkerBootstrap;
use Spawn\Laravel\Http\Client\AsyncHttpFactory;
use Spawn\Laravel\Log\RequestLogContext;
use Spawn\Laravel\Permission\AsyncPermissionRegistrar;
use Spawn\Laravel\Process\AsyncProcessFactory;
use Spawn\Laravel\Routing\AsyncRouter;
use Spawn\Laravel\Translation\AsyncCarbonTranslator;
use Spawn\Laravel\Translation\AsyncTranslator;
use Spawn\Laravel\View\AsyncViewFactory;
use WeakMap;

use function Async\await_all;
use function Async\current_coroutine;
use function Async\get_coroutines;
use function Async\timeout;

/**
 * Serves the requests of one test the way a worker serves them: one application, a context of its own per request.
 *
 * The test and its requests run in one coroutine. A transaction and its pooled connection belong to the coroutine that
 * opened them, so a request in a coroutine of its own would not see the rows of RefreshDatabase. What changes from
 * request to request is the context {@see RequestContext::current()} answers with.
 *
 * Between requests the test has a context of its own, a copy of what the last request left, so Auth::user() or a
 * session assertion sees that request's result. A copy, because a service that wrongly kept the request's auth manager
 * would otherwise be given the right user by the test's next actingAs(), and the defect would not show. The next
 * request starts in a new context as well, and gets there:
 *
 * - the test's instruments, and the stores that stand in for a real backend, as one object for the whole test: the
 *   fakes of Http and Process, the query log, the `array` cache store and session driver;
 * - what the test wrote, and not what the request before it wrote: configuration, locale, View::share(), the
 *   permission team, the users put on the guards, and the per-request services the test resolved before its first
 *   request or changed later. Those stay the very objects the test holds, set back before each request to what the test
 *   made of them. One that holds the auth manager, the session or the request is built by the request itself, and what
 *   the test wrote to it is written again. Either ends with a request that writes over what the test wrote;
 * - the session's data, whoever wrote it, as a browser's cookie would bring it;
 * - everything else built anew.
 *
 * @internal Used through {@see RunsAsWorker}.
 */
final class TestWorker
{
    /** Per-request services a request always builds itself: they hold its request, its session or its route. */
    private const ALWAYS_NEW = [
        ScopedService::REQUEST->value,
        ScopedService::SESSION->value,
        ScopedService::SESSION_STORE->value,
        ScopedService::REDIRECT->value,
        ScopedService::AUTH->value,
        ScopedService::AUTH_DRIVER->value,
        ResponseFactory::class,
        StartSession::class,
        Route::class,
    ];

    /** How long a coroutine the request left running may take, in milliseconds, before it is cancelled. */
    private const LEFTOVER_TIMEOUT_MS = 5_000;

    /** How long a cancelled one may take to clean up, in milliseconds. */
    private const CLEANUP_TIMEOUT_MS = 500;

    /** What the CSRF check is told to skip: '*', in a spelling an application does not use for a rule of its own. */
    private const EVERY_PATH = '**';

    /** The running request's context, or the test's own between requests. RequestContext holds it weakly. */
    private Context $context;

    private bool $serving = false;

    private readonly WrittenValue $config;

    private readonly WrittenValue $locale;

    private readonly WrittenValue $fallbackLocale;

    private readonly WrittenValue $carbonLocale;

    /** @var list<WrittenValue> those above among them */
    private array $values;

    /** @var array<string, Authenticatable> by guard, the users the test put there */
    private array $usersByTest = [];

    /** @var array<string, Authenticatable> by guard, the users the last request left */
    private array $usersLeft = [];

    /** @var array<string, ServiceState> by alias, the per-request services the test made its own */
    private array $servicesByTest = [];

    /** @var array<string, ServiceChanges> by alias, what the test wrote to services a request has to build itself */
    private array $changesByTest = [];

    /** @var array<string, ServiceChanges> by alias, what a service built in the current context is given */
    private array $replayed = [];

    /** @var WeakMap<object, array<string, mixed>> a per-request service's snapshot as the container built it */
    private WeakMap $asBuilt;

    /** @var WeakMap<object, array<string, mixed>> a per-request service's snapshot before the test could change it */
    private WeakMap $untouched;

    /** @var array<string, ServiceChanges> by alias, what the test wrote to those of $servicesByTest */
    private array $changesOfOwn = [];

    /** @var array<string, array<string, mixed>> by alias, the snapshots of $servicesByTest as the request got them */
    private array $given = [];

    /** @var array<string, int> by connection name, the transaction level the running request started at */
    private array $transactionFloor = [];

    /** Whether the database was already refreshed when the running request started. */
    private bool $refreshedBefore = false;

    /** Whether the test has sent a request. */
    private bool $served = false;

    /** The coroutine the test runs in. */
    private readonly Coroutine $coroutine;

    /** @var WeakMap<Connection, true> the connections that refuse a query from another coroutine */
    private WeakMap $guarded;

    /** @var array<int, true> by coroutine id, those that ran before the request started */
    private array $coroutinesBefore = [];

    /** The running request, or the last one, as "GET /path". */
    private string $request = '';

    /** @var array<string, array<string, array<string, string>>> see takeCaptures() */
    private array $captures = [];

    private function __construct(
        private readonly AsyncApplication $app,
        private readonly bool $lazilyRefreshed,
    ) {
        $this->context = new Context();
        $this->asBuilt = new WeakMap();
        $this->untouched = new WeakMap();
        $this->guarded = new WeakMap();
        $this->coroutine = current_coroutine();
        $this->config = new WrittenValue(AsyncConfig::CTX_KEY, $app->make('config')->all());
        $this->values = [
            $this->config,
            new WrittenValue(RequestLogContext::KEY),
            $this->locale = new WrittenValue(AsyncTranslator::CTX_KEY),
            $this->fallbackLocale = new WrittenValue(AsyncTranslator::CTX_FALLBACK),
            $this->carbonLocale = new WrittenValue(AsyncCarbonTranslator::CTX_KEY),
            new WrittenValue(AsyncViewFactory::CTX_KEY),
        ];

        // The adapter extends spatie's class, which only an application that installed the package has.
        if (class_exists(PermissionRegistrar::class)) {
            $this->values[] = new WrittenValue(AsyncPermissionRegistrar::CTX_TEAM_ID);
        }
    }

    /**
     * Take an application that has just booted to the state a worker serves requests in.
     *
     * @param  bool  $lazilyRefreshed  the test uses LazilyRefreshDatabase, which opens the test's own transaction at
     *   the first query, inside a request as often as not
     */
    public static function start(AsyncApplication $app, bool $lazilyRefreshed = false): self
    {
        WorkerBootstrap::runForTests($app);

        $worker = new self($app, $lazilyRefreshed);

        RequestContext::begin($worker->context);
        $app->betweenRequests(true);

        $config = $app->make('config');

        if ($config instanceof AsyncConfig) {
            $config->observeWrites($worker->configWritten(...));
        }

        $app->observePerRequest($worker->perRequestBuilt(...), $worker->droppedByTest(...));

        return $worker;
    }

    /**
     * Open the context $request is served in. Everything from here to endRequest() is the request's.
     */
    public function beginRequest(Request $request): void
    {
        $this->endRequest();

        $services = $this->app->perRequestInstances();
        $this->noteUsers($services['auth'] ?? null);
        $this->noteServices($services);
        $this->switchForgeryCheck();

        $this->app->betweenRequests(false);
        $this->serving = true;

        $this->switchContext(
            static fn (WrittenValue $value, Context $test, Context $request) => $value->carry($test, $request),
        );
        $this->context->set(ScopedService::REQUEST, $request);
        $this->request = $request->method().' '.$request->getPathInfo();

        $this->replayed = $this->changesByTest;

        foreach ($this->servicesByTest as $alias => $state) {
            $this->app->instance($alias, $state->restore());
            $this->given[$alias] = ServiceChanges::snapshot($state->service);
        }

        $this->copySession($services['session'] ?? null);
        $this->copyAuth($services['auth'] ?? null, $this->usersByTest);

        // What the test deferred runs once, after this request.
        unset($this->servicesByTest[DeferredCallbackCollection::class]);

        $this->served = true;
        $this->transactionFloor = $this->transactionLevels();
        $this->refreshedBefore = RefreshDatabaseState::$lazilyRefreshed;
        $this->coroutinesBefore = array_fill_keys(
            array_map(static fn (Coroutine $c): int => $c->getId(), get_coroutines()),
            true,
        );
        $this->guardConnections();
    }

    /**
     * Do what a server does once a request has been answered and terminated, and hand its context to the test.
     * Does nothing when no request is open.
     */
    public function endRequest(): void
    {
        if (! $this->serving) {
            return;
        }

        // In the request's context still, which is where they would run in a worker.
        $this->finishLeftovers();

        $floor = $this->transactionFloor;

        if ($this->lazilyRefreshed && ! $this->refreshedBefore && RefreshDatabaseState::$lazilyRefreshed) {
            // Every connection that is in a transaction now had its first level opened by the refresh.
            $floor = array_map(static fn (int $level): int => min($level, 1), $this->transactionLevels());
        }

        TransactionSweep::afterRequest($this->app, $floor);

        $services = $this->app->perRequestInstances();
        $captures = $this->app->perRequestCaptures(
            exceptTestDoubles: true,
            alsoPerRequest: self::objectsOf($services) + ['user' => self::usersOf($services['auth'] ?? null)],
        );

        if ($captures !== []) {
            $this->captures[$this->request] = $captures;
        }

        $wired = $this->wiredOf($services);
        $this->replayed = $this->changesOf($wired, $services) + $this->changesByTest;
        $this->dropOverwritten($services);
        $request = $this->context;

        $this->switchContext(
            static fn (WrittenValue $value, Context $request, Context $test) => $value->leave($request, $test),
        );

        foreach ([ScopedService::REQUEST, AsyncRouter::CTX_CURRENT_ROUTE, AsyncRouter::CTX_CURRENT_REQUEST] as $key) {
            $this->shareKey($key, $request, $this->context);
        }

        // One of the test's own that the request dropped is the test's still.
        $services += array_map(static fn (ServiceState $state): object => $state->service, $this->servicesByTest);

        foreach (array_diff_key(self::ownServices($services), $wired) as $alias => $service) {
            $copy = $this->forTest($alias, $service);
            $this->app->instance($alias, $copy);
            $this->untouched[$copy] = ServiceChanges::snapshot($copy);

            if (isset($this->asBuilt[$service])) {
                $this->asBuilt[$copy] = $this->asBuilt[$service];
            }
        }

        $this->copySession($services['session'] ?? null);
        $this->copyAuth($services['auth'] ?? null, self::usersOf($services['auth'] ?? null));
        $this->usersLeft = self::usersOf($this->app->perRequestInstances()['auth'] ?? null);

        $this->serving = false;
        $this->app->betweenRequests(true);
    }

    /**
     * The shared services that kept an object of a request, since the last call. In a worker each answers every later
     * request with it, which a test of one request does not otherwise notice.
     *
     * @return array<string, array<string, array<string, string>>> by request, as "GET /path", then by alias: the path
     *   to the object => the per-request alias it serves
     */
    public function takeCaptures(): array
    {
        [$captures, $this->captures] = [$this->captures, []];

        return $captures;
    }

    /**
     * Give the process back in the state an application booted the ordinary way expects.
     */
    public function stop(): void
    {
        $this->serving = false;

        RequestContext::end();
        FacadeCache::clearResolvedInstances();
        FacadeCache::resumeCaching();
    }

    /**
     * Put a new context in place of the current one, with the test's instruments and the written values in it.
     *
     * @param  Closure(WrittenValue, Context, Context): void  $move  takes a value from the old context to the new
     */
    private function switchContext(Closure $move): void
    {
        $from = $this->context;
        $this->context = new Context();

        $this->shareInstruments($from, $this->context);

        foreach ($this->values as $value) {
            $move($value, $from, $this->context);
        }

        RequestContext::begin($this->context);
    }

    /**
     * Wait for the coroutines the request started and did not wait for: once the next context is in place they would
     * read it instead of their own request's. Those they start in turn are waited for as well.
     */
    private function finishLeftovers(): void
    {
        $deadline = hrtime(true) / 1e6 + self::LEFTOVER_TIMEOUT_MS;

        while (($left = $this->leftovers()) !== []) {
            try {
                [, $failures] = await_all($left, timeout(max(1, (int) ($deadline - hrtime(true) / 1e6))));
            } catch (OperationCanceledException) {
                foreach ($this->leftovers() as $coroutine) {
                    error_log('[async] a coroutine the request started at '.$coroutine->getSpawnLocation()
                        .' was still running '.self::LEFTOVER_TIMEOUT_MS.' ms after the response; cancelled');
                    $coroutine->cancel();
                }

                $this->awaitCancelled();

                return;
            }

            // The request has been answered, so they do not change the response.
            foreach ($failures as $failure) {
                error_log('[async] a coroutine the request did not wait for failed: '.$failure);
            }
        }
    }

    /**
     * Let the cancelled coroutines clean up in the context of their request.
     */
    private function awaitCancelled(): void
    {
        try {
            await_all($this->leftovers(), timeout(self::CLEANUP_TIMEOUT_MS));
        } catch (OperationCanceledException) {
            error_log('[async] a cancelled coroutine of the request is still running');
        }
    }

    /**
     * @return array<int, Coroutine> the coroutines started since the request began and still running
     */
    private function leftovers(): array
    {
        return array_filter(
            get_coroutines(),
            fn (Coroutine $c): bool => $c !== $this->coroutine && ! isset($this->coroutinesBefore[$c->getId()])
                && ! $c->isCompleted(),
        );
    }

    /**
     * Refuse a query of a coroutine the request spawns while the test holds a transaction open: it would run on another
     * connection, where the rows of the test do not exist and what it writes is not rolled back.
     */
    private function guardConnections(): void
    {
        foreach ($this->connections() as $connection) {
            if (isset($this->guarded[$connection])) {
                continue;
            }

            $this->guarded[$connection] = true;

            $refuse = function (mixed ...$arguments) use ($connection): void {
                $name = $connection->getName();
                $held = ($this->transactionFloor[$name] ?? 0) > 0
                    || ($this->lazilyRefreshed && RefreshDatabaseState::$lazilyRefreshed);

                if ($held && current_coroutine() !== $this->coroutine) {
                    throw new LogicException("A coroutine spawned by the request used the connection '{$name}' while "
                        .'the test holds a transaction on it. A transaction belongs to the coroutine that opened it, '
                        ."so this one sees none of the test's rows. Use DatabaseTruncation instead of RefreshDatabase "
                        .'or DatabaseTransactions in this test, on a database that is not :memory:.');
                }
            };

            $connection->beforeExecuting($refuse);
            $connection->beforeStartingTransaction($refuse);
        }
    }

    private function shareInstruments(Context $from, Context $to): void
    {
        $keys = [AsyncHttpFactory::CTX_KEY, AsyncProcessFactory::CTX_KEY];

        if ($this->app->resolved('cache') && ($cache = $this->app->make('cache')) instanceof CacheManager) {
            foreach ((fn (): array => $this->stores)->call($cache) as $repository) {
                $store = $repository->getStore();

                if ($store instanceof AsyncArrayStore) {
                    $keys[] = (fn (): string => $this->stateKey)->call($store);
                }
            }
        }

        foreach ($keys as $key) {
            $this->shareKey($key, $from, $to);
        }

        foreach ($this->connections() as $connection) {
            if (method_exists($connection, 'shareRequestState')) {
                $connection->shareRequestState($from, $to);
            }
        }
    }

    private function shareKey(string|object $key, Context $from, Context $to): void
    {
        if (($value = $from->find($key)) !== null) {
            $to->set($key, $value, replace: true);
        }
    }

    /**
     * @param  array<string, object>  $services  by alias
     * @return array<string, object> without those every context builds for itself
     */
    private static function ownServices(array $services): array
    {
        return array_diff_key($services, array_flip(self::ALWAYS_NEW));
    }

    /**
     * Give a per-request service the container has just built what was written to the one before it.
     */
    private function perRequestBuilt(string $alias, object $service): void
    {
        $this->asBuilt[$service] = ServiceChanges::snapshot($service);
        ($this->replayed[$alias] ?? null)?->applyTo($service);
        $this->untouched[$service] = ServiceChanges::snapshot($service);
    }

    /**
     * @param  list<string>  $keys
     */
    private function configWritten(array $keys): void
    {
        if ($this->serving) {
            return;
        }

        foreach ($keys as $key) {
            $this->config->writtenByTest($key);

            // setLocale() and setFallbackLocale() write the configuration and the translators together.
            match ($key) {
                'app.locale' => [$this->locale->writtenByTest(), $this->carbonLocale->writtenByTest()],
                'app.fallback_locale' => $this->fallbackLocale->writtenByTest(),
                default => null,
            };
        }
    }

    private function droppedByTest(string $alias): void
    {
        unset(
            $this->servicesByTest[$alias],
            $this->changesOfOwn[$alias],
            $this->changesByTest[$alias],
            $this->replayed[$alias],
        );
    }

    /**
     * Take in the per-request services the test made its own: every one it resolved before its first request, and later
     * those it changed. Of one that holds an auth manager, a session or a request only the changes are taken: in a
     * request the object would answer for the test.
     *
     * @param  array<string, object>  $services  by alias, what the test's context holds
     */
    private function noteServices(array $services): void
    {
        $wired = $this->wiredOf($services);
        $answersForOneRequest = $this->answersForOneRequest($services);

        foreach (self::ownServices($services) as $alias => $service) {
            if (! isset($wired[$alias])) {
                if (! $this->served || ($this->untouched[$service] ?? null) !== ServiceChanges::snapshot($service)) {
                    $this->servicesByTest[$alias] = new ServiceState($service);
                    unset($this->changesOfOwn[$alias]);

                    if (isset($this->asBuilt[$service])) {
                        $this->changesOfOwn[$alias] = ServiceChanges::since(
                            $this->asBuilt[$service],
                            $service,
                            $answersForOneRequest,
                        );
                    }
                }

                continue;
            }

            // One that got hold of an auth manager or the like since the last request.
            if (isset($this->servicesByTest[$alias], $this->changesOfOwn[$alias])) {
                $this->changesByTest[$alias] = $this->changesOfOwn[$alias];
            }

            unset($this->servicesByTest[$alias], $this->changesOfOwn[$alias]);

            // One that extend() has put there is made again by the extender.
            $before = $this->untouched[$service] ?? null;
            $changes = $before === null ? null : ServiceChanges::since($before, $service, $answersForOneRequest);

            if ($changes !== null && ! $changes->isEmpty()) {
                $this->changesByTest[$alias] = ($this->changesByTest[$alias] ?? null)?->with($changes) ?? $changes;
            }
        }
    }

    /**
     * What the test wrote to a service holds until a request writes over it: the requests after that one get the
     * service as the container builds it, as in a worker. Values a service read for the test, such as settings from the
     * database, would hide what the request saved.
     *
     * @param  array<string, object>  $services  by alias, all the request holds
     */
    private function dropOverwritten(array $services): void
    {
        $answersForOneRequest = $this->answersForOneRequest($services);

        foreach (array_intersect_key($this->servicesByTest, $this->changesOfOwn) as $alias => $state) {
            $left = $this->changesOfOwn[$alias]->outlasting(
                $this->given[$alias],
                ServiceChanges::snapshot($state->service),
                $answersForOneRequest,
            );

            $state->take($left?->values() ?? $this->asBuilt[$state->service], only: $left === null);
            $this->changesOfOwn[$alias] = $left;
        }

        $this->changesOfOwn = array_filter($this->changesOfOwn);

        foreach (array_intersect_key($this->changesByTest, $services) as $alias => $changes) {
            if (isset($this->untouched[$services[$alias]])) {
                $this->changesByTest[$alias] = $changes->outlasting(
                    $this->untouched[$services[$alias]],
                    ServiceChanges::snapshot($services[$alias]),
                    $answersForOneRequest,
                );
            }
        }

        $this->changesByTest = array_filter($this->changesByTest);
    }

    /**
     * What the request made of the services it built, by alias.
     *
     * @param  array<string, object>  $wired  by alias
     * @param  array<string, object>  $services  by alias, all the request holds
     * @return array<string, ServiceChanges>
     */
    private function changesOf(array $wired, array $services): array
    {
        $changes = [];
        $answersForOneRequest = $this->answersForOneRequest($services);

        foreach ($wired as $alias => $service) {
            if (isset($this->asBuilt[$service])) {
                $earlier = $this->replayed[$alias] ?? null;
                $changes[$alias] = ServiceChanges::since(
                    $this->asBuilt[$service],
                    $service,
                    $answersForOneRequest,
                    $earlier,
                );
            }
        }

        return $changes;
    }

    /**
     * Those of the services that hold what answers for one request only, themselves or through another service.
     *
     * @param  array<string, object>  $services  by alias, what the current context holds
     * @return array<string, object> by alias
     */
    private function wiredOf(array $services): array
    {
        $audit = $this->app->perRequestAudit(self::objectsOf($services));
        $holds = array_map($audit->capturesIn(...), self::ownServices($services));
        $answering = array_fill_keys([...self::ALWAYS_NEW, ...array_keys(self::objectsOf([]))], true);
        $wired = [];

        do {
            $known = count($wired);

            foreach ($holds as $alias => $captures) {
                if (array_intersect_key(array_flip($captures), $answering + $wired) !== []) {
                    $wired[$alias] = $services[$alias];
                }
            }
        } while (count($wired) > $known);

        return $wired;
    }

    /**
     * @param  array<string, object>  $services  by alias, what the current context holds
     * @return Closure(object): bool whether an object belongs to the current request, or holds one that does
     */
    private function answersForOneRequest(array $services): Closure
    {
        $audit = $this->app->perRequestAudit(self::objectsOf($services));

        return static fn (object $value): bool => $audit->isPerRequest($value) || $audit->capturesIn($value) !== [];
    }

    /**
     * The guards and the session stores, which the container does not know as per-request services.
     *
     * @param  array<string, object>  $services  by alias
     * @return array<string, object[]> by the name a report gives them
     */
    private static function objectsOf(array $services): array
    {
        return [
            'auth guard' => self::guardsOf($services['auth'] ?? null),
            'session store' => ($services['session'] ?? null)?->getDrivers() ?? [],
        ];
    }

    /**
     * What the test finds under $alias after a request: the object it holds already, or a copy of the request's.
     */
    private function forTest(string $alias, object $service): object
    {
        $isTests = ($this->servicesByTest[$alias] ?? null)?->service === $service;

        return $isTests || ! (new ReflectionObject($service))->isCloneable() ? $service : clone $service;
    }

    private function copySession(?object $manager): void
    {
        if (! $manager instanceof SessionManager) {
            return;
        }

        ManagerRegistrations::seed($this->app->make('session'), $manager);

        foreach ($manager->getDrivers() as $name => $store) {
            $fresh = $this->app->make('session')->driver($name);
            $attributes = $store->all();

            // As they are: put() would read a dot in a key as a path.
            (function () use ($attributes): void {
                $this->attributes = $attributes;
            })->call($fresh);

            $fresh->setId($store->getId());
            $fresh->setRequestOnHandler($this->app->make('request'));

            if ($store->getHandler() instanceof ArraySessionHandler) {
                $fresh->setHandler($store->getHandler());
            }
        }
    }

    /**
     * Take in that the test signed a user in on $guard, the very user the last request left there included, or signed
     * the user of it out.
     */
    public function signedIn(string $guard): void
    {
        unset($this->usersLeft[$guard]);
    }

    /**
     * Skip the check of the CSRF token where Laravel skips it for a test: in the environment `testing`, read for every
     * request. Laravel also asks runningInConsole(), which a worker answers with false.
     */
    private function switchForgeryCheck(): void
    {
        if ($this->app->runningUnitTests()) {
            PreventRequestForgery::except(self::EVERY_PATH);

            return;
        }

        $skipped = new ReflectionProperty(PreventRequestForgery::class, 'neverVerify');
        $skipped->setValue(null, array_values(array_diff($skipped->getValue(), [self::EVERY_PATH])));
    }

    /**
     * Take in the users the test put on the guards, or took off them, since the last request ended.
     */
    private function noteUsers(?object $manager): void
    {
        $users = self::usersOf($manager);

        foreach ($this->usersByTest + $this->usersLeft + $users as $guard => $_) {
            $user = $users[$guard] ?? null;

            if ($user !== ($this->usersLeft[$guard] ?? null)) {
                $this->usersByTest[$guard] = $user;
            } elseif ($user !== ($this->usersByTest[$guard] ?? null)) {
                // The request logged the test's user out, or switched to another.
                unset($this->usersByTest[$guard]);
            }
        }

        $this->usersByTest = array_filter($this->usersByTest);
    }

    /**
     * @param  array<string, Authenticatable>  $users  by guard, the users to sign in on the new manager
     */
    private function copyAuth(?object $manager, array $users): void
    {
        if (! $manager instanceof AuthManager) {
            return;
        }

        $fresh = $this->app->make('auth');
        AsyncAuthManager::seedInto($fresh, $manager);

        foreach ($users as $name => $user) {
            $guard = $fresh->guard($name);
            $events = method_exists($guard, 'getDispatcher') ? $guard->getDispatcher() : null;

            // The user is signed in already, and the event of it was heard then.
            if ($events !== null) {
                $guard->setDispatcher(new NullDispatcher($events));
            }

            $guard->setUser($user);

            if ($events !== null) {
                $guard->setDispatcher($events);
            }
        }
    }

    /**
     * @return array<string, Authenticatable> by guard name
     */
    private static function usersOf(?object $manager): array
    {
        $users = [];

        foreach (self::guardsOf($manager) as $name => $guard) {
            if (method_exists($guard, 'hasUser') && $guard->hasUser()) {
                $users[$name] = $guard->user();
            }
        }

        return array_filter($users);
    }

    /**
     * @return array<string, object> by name, the guards the manager has built
     */
    private static function guardsOf(?object $manager): array
    {
        return $manager instanceof AuthManager ? (fn (): array => $this->guards)->call($manager) : [];
    }

    /**
     * @return array<string, int> by connection name
     */
    private function transactionLevels(): array
    {
        $levels = [];

        foreach ($this->connections() as $connection) {
            $levels[$connection->getName() ?? '(unnamed)'] = $connection->transactionLevel();
        }

        return $levels;
    }

    /**
     * @return array<string, Connection>
     */
    private function connections(): array
    {
        return $this->app->resolved('db') ? $this->app->make('db')->getConnections() : [];
    }
}
