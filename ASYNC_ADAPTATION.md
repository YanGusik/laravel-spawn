# Async Adaptation

Laravel components and third-party packages adapted for safe concurrent execution in TrueAsync coroutines.

## How It Works

In async mode, multiple HTTP requests execute concurrently inside a single PHP worker process. Each request runs in its own coroutine with an isolated `Scope`. All singletons, static properties, and global state are **shared** between concurrent requests.

`laravel-spawn` adapts Laravel's core services so that per-request state is automatically isolated via `current_context()`, while shared read-only state (config values, translation caches, route definitions) remains shared for performance.

**You don't need to change your application code.** Standard Laravel patterns (middleware, controllers, Eloquent, Blade) work as expected. This document describes what to **avoid** and what has been adapted.

---

## Adapted Components

### Core Laravel

| Component | Adapter | What's Isolated |
|---|---|---|
| **Request** | `ScopedService::REQUEST` | Full request object per coroutine |
| **Auth** | `ScopedService::AUTH` + `ScopedServiceProxy` + [`AsyncAuthManager`](src/Auth/AsyncAuthManager.php) | Guards, authenticated user (driver registrations stay shared) |
| **Session** | `ScopedService::SESSION` + `ScopedService::SESSION_STORE` + `ScopedServiceProxy` | Session data, including the store the session guard authenticates from |
| **Cookie** | `ScopedService::COOKIE` | Queued cookies |
| **View / Blade** | [`AsyncViewFactory`](src/View/AsyncViewFactory.php) — one factory, per-request render state | `View::share()` data and the whole render state: `@section`, `@push`, components, slots, fragments, loops, `@once` |
| **Blade compiler** | [`AsyncBladeCompiler`](src/View/AsyncBladeCompiler.php) — one compiler, per-coroutine compile state | The template being compiled, its raw blocks, footers and open components, and the echo format. Directives, component aliases and precompilers stay worker-wide |
| **View namespaces** | [`AsyncViewFinder`](src/View/AsyncViewFinder.php) | `View::replaceNamespace()`, which a markdown mail and an error page call to render, per coroutine and per request. `View::addNamespace()` stays worker-wide |
| **Routing** | [`AsyncRouter`](src/Routing/AsyncRouter.php) | Current route and request; `respondWithRoute()` runs a copy of the named route for the request being served |
| **Database** | [`CoroutineTransactions`](src/Database/CoroutineTransactions.php) | Transaction depth counter |
| **Database connections** | [`AsyncDatabaseManager`](src/Database/AsyncDatabaseManager.php) | A connection whose settings the request changed, and what it registers with `DB::connectUsing()`, `DB::build()` and `DB::extend()`. Registered at boot, they are the worker's and pooled |
| **Database cache store, queue and job batches** | [`ServiceConnections`](src/Database/ServiceConnections.php) in [`AsyncDatabaseStore`](src/Cache/AsyncDatabaseStore.php), [`AsyncDatabaseQueue`](src/Queue/AsyncDatabaseQueue.php), [`AsyncDatabaseBatchRepository`](src/Bus/AsyncDatabaseBatchRepository.php) — one object each | The connection behind them: what its name stands for in the request |
| **Password broker** | per request (in `AsyncServiceProvider`) | The connection of its tokens, and the request's user provider |
| **Translation** | [`AsyncTranslator`](src/Translation/AsyncTranslator.php) | Active locale and fallback (shared `$loaded` cache); the switch that turns `handleMissingKeysUsing()` off inside `has()` and the callback, per coroutine |
| **Carbon** | [`AsyncCarbonTranslator`](src/Translation/AsyncCarbonTranslator.php) as Carbon's default translator | The locale of dates and intervals, which `App::setLocale()` sets through Carbon's own service provider. `Carbon::setTestNow()` and the rest of Carbon's settings stay process-wide |
| **Notifications** | [`AsyncChannelManager`](src/Notifications/AsyncChannelManager.php) | `Notification::locale()`, per request until a send uses it, and the locale of a send in progress. The channels stay worker-wide |
| **Config** | [`AsyncConfig`](src/Config/AsyncConfig.php) | `config()->set()` overlay per coroutine |
| **Events** | [`AsyncDispatcher`](src/Events/AsyncDispatcher.php) | `defer()` state (deferring flag, deferred queue) |
| **Facades** | [`ScopedServiceProxy`](src/Foundation/ScopedServiceProxy.php) in the facade cache | Every per-request alias, including the ones a proxy cannot be returned for (`redirect`, `cookie`) |
| **URL** | `scopedSingleton` (in `AsyncServiceProvider`), cloned from the boot-time generator | The generator's request, cached root and scheme; the response factory's redirector |
| **Vite** | `scopedSingleton` (in `AsyncServiceProvider`) | CSP nonce and preloaded assets |
| **Terminating callbacks** | `AsyncApplication::terminating()` | The callbacks a request registers, run at its end and dropped with it |
| **Trusted proxies** | [`PerRequestTrustedProxies`](src/Http/Middleware/PerRequestTrustedProxies.php) around `TrustProxies` and its subclasses | The proxies `TrustProxies` trusted for the request, `*` and `REMOTE_ADDR` included. The set of trusted headers stays worker-wide |
| **HTTP Client** | [`AsyncHttpFactory`](src/Http/Client/AsyncHttpFactory.php) — one factory, per-request stub state | `Http::fake()`, recorded requests, response sequences, `preventStrayRequests()`. Global middleware and options stay worker-wide |
| **Process** | [`AsyncProcessFactory`](src/Process/AsyncProcessFactory.php) — one factory, per-request fake state | `Process::fake()`, recorded processes, `preventStrayProcesses()`. Macros stay worker-wide |
| **Log** | [`AsyncLogManager`](src/Log/AsyncLogManager.php) building [`AsyncLogger`](src/Log/AsyncLogger.php) channels | `Log::withContext()` tags, per request. Channels stay memoised, and `Log::shareContext()` stays process-wide |
| **Eloquent statics** | copies of `Concerns\GuardsAttributes`, `Concerns\HasEvents`, `Concerns\HasTimestamps`, `Model` and `BroadcastsEvents` (in [`EloquentOverrides`](src/Database/Eloquent/EloquentOverrides.php)) | The windows `Model::unguarded()`, `withoutTimestamps()`, `withoutTouching()`, `withoutBroadcasting()` and `isset($model->attribute)` open, and the dispatcher `Model::withoutEvents()` installs. `Model::unguard()`, `Model::setEventDispatcher()`, `shouldBeStrict()` and `preventAccessingMissingAttributes()` stay process-wide |
| **Mail** | [`MailPool`](src/Mail/MailPool.php) installing [`PooledTransport`](src/Mail/PooledTransport.php) on SMTP mailers | The SMTP connection: a send borrows one for the message it carries, up to `async.mail_pool.max` at a time. The mailer's global addresses stay worker-wide |

### Third-Party Packages

| Package | Adapter | What's Isolated |
|---|---|---|
| **spatie/laravel-permission** | [`AsyncPermissionRegistrar`](src/Permission/AsyncPermissionRegistrar.php) | Team ID, wildcard permission index |
| **inertiajs/inertia-laravel** | [`AsyncResponseFactory`](src/Inertia/AsyncResponseFactory.php) | Every property of the stock factory: sharedProps, rootView, version, encryptHistory, urlResolver, componentTransformer. The SSR gateway is per request too |
| **laravel/socialite** | `scopedSingleton` (in `AsyncServiceProvider`) | Fresh manager per coroutine (drivers cache stale request) |
| **laravel/telescope** | [`CoroutineSafeRecording`](src/Telescope/CoroutineSafeRecording.php) trait + class substitution | entriesQueue, updatesQueue, shouldRecord per coroutine |
| **barryvdh/laravel-debugbar** | [`AsyncDebugbar`](src/Debugbar/AsyncDebugbar.php) | One instance per worker; the request, on/off, request id, HTTP driver, injection flag, collected data and the accumulating collectors per request; the CSP nonce set for each render |
| **laravel/mcp** | `scopedSingleton` + `scopedSeeder` (in `AsyncServiceProvider`) | A client manager per request, with the client factories registered at boot |
| **sentry/sentry-laravel** | [`RequestRuntimeContextStorage`](src/Sentry/RequestRuntimeContextStorage.php), `HubAdapter` under `HubInterface` | Hub, scope, breadcrumbs and transaction per request, through the facade, the container, the log channel and the global functions; the tracing middleware and transaction finisher per request; a copy of each event listener per request ([`PerRequestListeners`](src/Sentry/PerRequestListeners.php)), so the spans of database transactions, HTTP client calls, cache commands and queued jobs close in their own request |

The coroutines a request spawns share its Sentry hub: there is no hook to give each a hub of
its own. One that traces its own work starts a span with `$parent->startChild()` and finishes
it; `setSpan()` from concurrent coroutines replaces the one current span the others read too.
Livewire's tracing hooks are registered on Livewire's own manager, not the event dispatcher,
and stay one per worker.

---

## Safe — No Adaptation Needed

Nothing in these keeps state a request writes, so one worker serving many requests changes
nothing about them:

Queue except its `database` driver, Validation, Filesystem, Encryption, Hashing, Pagination, Sanctum,
Passport, Scout, Cashier, Horizon.

## Shared per worker — one object, and no per-request reset

Each of these is memoised for the life of the process, so what one request sets on it, the
next request reads ([#65](https://github.com/YanGusik/laravel-spawn/issues/65)). They are
listed rather than adapted, and the fixes are open. The mail entry is a reading of the
framework source and nothing more.

| Component | The object | What crosses |
|---|---|---|
| **Mail** | `MailManager::$mailers` | `Mailer::alwaysTo()`, `alwaysFrom()`, `alwaysReplyTo()` and `alwaysReturnPath()` write to the memoised mailer. Not reproduced. The connection under that mailer is pooled, so what is left is these four addresses |

The rate limiter belongs to no row above, because nothing of a request is kept on the shared
object. `RateLimiter::tooManyAttempts()` reads the counter and `hit()` raises it, with nothing
atomic spanning the two, so callers whose read lands before the first write are all admitted.
The window is Laravel's and no store closes it — it lies between two calls into the store —
but what concurrency sets is how many callers fit inside it: under php-fpm the worker count,
here whatever arrives together. Measured against `throttle:5,1` on a store costing one
millisecond a call: a burst of 10 admitted 10 and a burst of 500 admitted 500, while the same
100 requests spaced a millisecond apart admitted 8 (`tests/proof/measure_throttle_fanout.php`).

[`AtomicThrottleRequests`](src/Http/Middleware/AtomicThrottleRequests.php) answers the
`throttle` alias in async mode and charges before it decides: `hit()` returns the count after
raising it and is atomic in itself, so one call replaces the pair. The rejected request pays
for its attempt, which upstream does not charge it; the decay window is not extended by that,
and the headers are identical. Turn it off with `async.atomic_throttle => false`.

[`AtomicRateLimiter`](src/Cache/AtomicRateLimiter.php) does the same for `RateLimiter::attempt()`,
under the same option: it charges before it runs the callback, and gives the attempt back when
the callback throws.

What is left is not closed. `RateLimiter::tooManyAttempts()` and `hit()` called by hand are two
calls still: `attempt()`, or a decision on what `hit()` returns, has no window. A limit
declared with an `afterCallback` is charged after the response, so its pre-check is all there
is. And `ThrottleRequestsWithRedis`, which an application wires up by hand, throws away the
verdict its own atomic script returns (`ThrottleRequestsWithRedis.php:99,120`) and re-asks in a
second call — read from the source, not measured here.

---

## Incompatible Packages

Disable these in async mode. They accumulate per-request data in singletons, causing memory leaks and data leakage between requests.

| Package | Issue |
|---|---|
| **livewire/livewire** | Deep per-request state in `LivewireManager`, `wire:stream` broken. Use Inertia instead |

---

## Writing Async-Safe Code

### Safe patterns (no changes needed)

```php
// Controllers — new instance per request
class UserController extends Controller
{
    public function show(User $user) { ... }  // ✅
}

// Eloquent — models are per-request objects
$user = User::find(1);           // ✅
$user->update(['name' => '...']);  // ✅

// Dependency injection — resolved per request for scoped services
public function __construct(Request $request) { ... }  // ✅

// Middleware setting locale — AsyncTranslator and AsyncCarbonTranslator handle this
App::setLocale($user->locale);   // ✅

// View::share() in middleware — AsyncViewFactory handles this
View::share('user', auth()->user());  // ✅

// Inertia::share() in middleware — AsyncResponseFactory handles this
Inertia::share('auth', fn() => ['user' => auth()->user()]);  // ✅

// config()->set() in middleware — AsyncConfig handles this
config(['app.locale' => 'ru']);  // ✅

// Queue dispatch — stateless; the database driver follows the request's connection
dispatch(new ProcessOrder($order));  // ✅

// Cache operations — stateless backends; the database store follows the request's connection
Cache::put('key', 'value', 60);  // ✅
Cache::get('key');                // ✅
```

### Unsafe patterns (avoid these)

```php
// ❌ Static mutable property in a service
class MyService
{
    private static array $cache = [];

    public function process($data)
    {
        // This cache is shared across ALL concurrent requests!
        self::$cache[$data->id] = $result;
    }
}
// ✅ Use instance property instead (service is created per request or use current_context())

// ❌ Number::useLocale() — mutates global static
Number::useLocale('de');
$price = Number::format(1234.5);  // Other request may change locale before this runs
// ✅ Pass locale as parameter
$price = Number::format(1234.5, locale: 'de');

// ❌ Number::withLocale() / withCurrency() around I/O — sets the same static for the length of the callback
Number::withLocale('de', fn () => Number::format($order->load('lines')->total));  // Any request may format in German meanwhile,
// and when two such callbacks overlap, the one that ends last puts the other's locale back, and it stays for the worker's life
// ✅ Load first, then format with the locale as a parameter
$total = $order->load('lines')->total;
$price = Number::format($total, locale: 'de');

// ❌ Carbon::setTestNow(), Carbon::withTestNow(), travelTo() while serving — the clock of the whole process
Carbon::withTestNow($day, fn () => $report->build());  // Every request reads that date meanwhile, and when two callbacks
// overlap, the one that ends last puts the other's date back: the worker's clock stands still until it is restarted
// ✅ Pass the date
$report->build($day);

// ❌ Once::flush() or Once::disable() in a request
Once::flush();    // Requests already running go back to Laravel's shared once() cache: one reads another's values
Once::disable();  // once() stops remembering for every request of the worker until Once::enable()
// ✅ once() itself is safe, on a shared service too: AsyncOnce keeps its values per request
// ✅ Call the closure without once() where a fresh value is needed

// ❌ Storing request state in a singleton property
class Analytics  // registered as singleton
{
    private array $events = [];

    public function track(string $event)
    {
        $this->events[] = $event;  // Accumulates across ALL requests — memory leak
    }
}
// ✅ Register as scoped binding instead of singleton
// $app->scoped(Analytics::class);

// ❌ Global variable or superglobal
$_SERVER['CUSTOM_HEADER'] = 'value';  // Shared across all coroutines
// ✅ Use the Request object
$request->headers->get('custom-header');
```

### Rules of thumb

1. **Don't write to static properties** during request handling. Static properties are shared across all coroutines. Read is fine if they're set at boot time.

2. **Don't store per-request data in singletons.** Use scoped bindings (`$app->scoped()`) or pass data through method arguments.

3. **Don't call `Once::flush()` or `Once::disable()` in a request.** Both are statics of Laravel's class, one per worker, and no adapter can intercept them. `once()` itself keeps its values per request, on singletons too.

4. **Don't use superglobals** (`$_GET`, `$_POST`, `$_SERVER`, `$_SESSION`). Use Laravel's `Request` object.

5. **Don't use `sleep()` / `usleep()`** — they block the entire event loop. Use `Async\delay()` instead.

6. **Closures are safe** if they resolve dependencies lazily: `fn() => $app['request']->url()` works because `$app['request']` is scoped per coroutine.

---

## Adapting Third-Party Packages

### Using config-based scoping

For simple cases where a singleton just needs to be per-request:

```php
// config/async.php
'scoped_services' => [
    \SomePackage\Manager::class,
],
```

### Using scopedSingleton

For packages that need a custom factory:

```php
$app->scopedSingleton(\SomePackage\Manager::class, function ($app) {
    return new Manager($app['config']['some-package']);
});
```

### Using scopedSeeder

A scoped service is rebuilt from its factory in every coroutine. Anything a provider
did to the object *after* it was constructed stays behind on the boot-time instance:

```php
// AuthServiceProvider::boot() — writes into the object, not into the factory
Auth::viaRequest('bot-user-token', $callback);
```

The coroutine gets a manager built by `new AuthManager($app)`, which knows nothing
about that driver. The symptom is a service behaving as if it had never been
configured — `Auth driver [bot-user-token] for guard [bot] is not defined`, a missing
macro, a handler that never fires.

Register how to carry the registrations over:

```php
$app->scopedSeeder(\SomePackage\Manager::class, function ($fresh, $bootTime) {
    $fresh->registerDrivers($bootTime->drivers());
});
```

The seeder receives the instance this coroutine has just built and the one bootstrap
left behind. Copy **registrations only**. Per-request state — resolved drivers, the
current user, the current request — is what scoping exists to keep apart, and copying
it reintroduces the very leak scoping prevents.

The boot-time instance is captured when async mode starts, after every provider has
booted, and never again. What follows from that:

- configuration done lazily, on first use inside a request, needs no seeder;
- a service the application never resolved during bootstrap has nothing to transfer —
  including one registered through `scopedSingleton()`, which has no boot-time instance
  by definition;
- a registration made *after* serving has begun reaches that coroutine and no other.
  A deferred provider loaded inside a request is the usual way to hit this: it is
  marked as loaded, never registers again, and every later coroutine is without it.
  Register such a driver eagerly, or from a provider that is not deferred.

A seeder only runs for an alias the container treats as scoped — one of
`ScopedService`, `scoped_services`, or `scopedSingleton()`. On any other alias it is
never called.

Set `'diagnostics' => true` in `config/async.php` to have the worker report at startup
which scoped services bootstrap configured and no seeder covers.

Anything built on `Illuminate\Support\Manager` — session, Socialite, and whatever an
application makes scoped — is served by
[`ManagerRegistrations`](src/Foundation/ManagerRegistrations.php), which adopts the
drivers registered through `extend()`:

```php
$app->scopedSeeder(SomePackage\Manager::class, ManagerRegistrations::seed(...));
```

`auth` has its own ([`AsyncAuthManager`](src/Auth/AsyncAuthManager.php)) because
`AuthManager` is not a `Manager`.

A service that is **not** scoped needs none of this. `Blade::directive()` and
`Blade::extend()` write into a shared compiler, `Cache::extend()` into a shared cache
manager: one object, configured once, seen by every coroutine.

### Writing a custom adapter

For packages where only some properties need isolation (like `AsyncViewFactory`):

1. Extend the original class
2. Add `bootCompleted()` to switch to async mode
3. Override methods that read/write per-request state to use `current_context()`
4. Keep shared state (caches, config) in the parent class

See [`AsyncTranslator`](src/Translation/AsyncTranslator.php) for a minimal example.

---

## PHPStan Rules

[`MutableStaticPropertyRule`](src/PHPStan/MutableStaticPropertyRule.php) scans for mutable static properties — the #1 source of coroutine state leaks.

[`UnscopedGuardSwitchRule`](src/PHPStan/UnscopedGuardSwitchRule.php) reports `Model::unguard()`
and `Model::reguard()`. The scoped `Model::unguarded(callable)` is held per coroutine here; the
pair has no callback to close and writes the class static on purpose, which is what a seeder
and a service provider mean and what request-handling code must not do.

```bash
# Scan a vendor package
phpstan analyse vendor/some/package/src --configuration=phpstan.neon

# Scan your own code
phpstan analyse app/ --configuration=phpstan.neon
```

309 findings in Laravel framework — all classified as safe (boot-time config, cooperative multitasking safe, or documented unsafe patterns). See [adaptation.md](adaptation.md) for the full analysis.
