<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher as DispatcherContract;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Events\AsyncDispatcher;
use Spawn\Laravel\Foundation\AsyncApplication;

use function Async\delay;

/**
 * The dispatcher is in use before the package replaces it: what listens on it, and what holds it, goes on working.
 */
class EventDispatcherAdoptionTest extends AsyncTestCase
{
    protected function tearDown(): void
    {
        Container::setInstance(null);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    /** @param  list<class-string<ServiceProvider>>  $early  providers whose names come before this package's */
    private function boot(array $early = []): AsyncApplication
    {
        $app = $this->appWithConfig(['async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]]]);
        $app->instance('files', new \Illuminate\Filesystem\Filesystem());
        $app->instance('env', 'testing');
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();
        EarlyListeningProvider::$heard = [];

        foreach ([...$early, AsyncServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        $app->boot();

        return $app;
    }

    private static function serve(AsyncApplication $app): void
    {
        $app->make('config')->bootCompleted();
        $app->make('events')->bootCompleted();
        $app->enableAsyncMode();
    }

    /** stancl/tenancy listens for JobProcessing in register(), and without it its jobs run with no tenant. */
    public function test_a_listener_an_earlier_provider_added_in_register_is_called_once(): void
    {
        $app = $this->boot([EarlyListeningProvider::class]);
        self::serve($app);

        $this->inRequest(function () use ($app) {
            $app->make('events')->dispatch('plain');
            $app->make(DispatcherContract::class)->dispatch('wild.card');
            Event::dispatch('by facade');
            $app->make('events')->dispatch('resolving');
            $app->make('events')->dispatch(new JobProcessing('sync', $this->createStub(\Illuminate\Contracts\Queue\Job::class)));
        });

        $this->assertInstanceOf(AsyncDispatcher::class, $app->make('events'));
        $this->assertSame(['plain', 'wild.card', 'by facade', 'resolving', 'job'], EarlyListeningProvider::$heard);
    }

    /** The console kernel, for one, is built with the dispatcher before any provider registers. */
    public function test_what_already_holds_the_dispatcher_shares_its_listeners(): void
    {
        $app = $this->boot([EarlyListeningProvider::class]);
        $held = EarlyListeningProvider::$held;
        $heard = [];

        $this->assertNotSame($held, $app->make('events'));
        $this->assertSame($app->make('events'), Event::getFacadeRoot());

        $app->make('events')->listen('later', function () use (&$heard) {
            $heard[] = 'added to the new one';
        });
        $app->make('events')->listen('lat*', function () use (&$heard) {
            $heard[] = 'its wildcard';
        });
        $held->listen('later', function () use (&$heard) {
            $heard[] = 'added to the held one';
        });

        $held->dispatch('later');
        $all = ['added to the new one', 'added to the held one', 'its wildcard'];
        $this->assertSame($all, $heard);

        $app->make('events')->dispatch('later');
        $this->assertSame([...$all, ...$all], $heard);

        $held->forget('later');
        $app->make('events')->dispatch('later');
        $this->assertCount(7, $heard);
    }

    /** A provider Laravel defers until an event hangs on a listener added before the first provider registers. */
    public function test_a_provider_deferred_until_an_event_is_registered_by_it(): void
    {
        $app = $this->appWithConfig(['async' => []]);
        $app->make('events')->listen('when', fn () => $app->instance('registered', true));
        $app->register(AsyncServiceProvider::class);

        $app->make('events')->dispatch('when');

        $this->assertTrue($app->bound('registered'));
    }

    public function test_the_resolvers_an_earlier_provider_set_are_kept(): void
    {
        $app = $this->boot([OwnResolversProvider::class]);

        $app->make('events')->listen('queued', QueuedListener::class);
        $app->make('events')->dispatch('queued', ['payload']);
        $app->make('events')->listen(AfterCommitEvent::class, fn () => OwnResolversProvider::$used[] = 'dispatched');
        $app->make('events')->dispatch(new AfterCommitEvent());

        $this->assertSame(['queue', 'transactions'], OwnResolversProvider::$used);
    }

    /** Laravel's EventServiceProvider binds resolvers that ask the container, and the package had to repeat them. */
    public function test_laravels_resolvers_ask_the_container(): void
    {
        $app = $this->boot();
        $queue = new RecordingQueue();
        $app->instance(QueueFactory::class, $queue);

        $app->make('events')->listen('queued', QueuedListener::class);
        $app->make('events')->dispatch('queued', ['payload']);

        $this->assertSame(1, $queue->pushed);
    }

    public function test_an_event_deferred_while_the_dispatcher_is_replaced_is_dispatched_after(): void
    {
        $app = $this->appWithConfig(['async' => []]);
        $heard = [];
        $app->make('events')->listen('deferred', function () use (&$heard) {
            $heard[] = 'deferred';
        });

        $app->make('events')->defer(function () use ($app, &$heard) {
            $app->register(AsyncServiceProvider::class);
            $app->make('events')->dispatch('deferred');
            $heard[] = 'callback';
        });
        $app->make('events')->dispatch('deferred');

        $this->assertSame(['callback', 'deferred', 'deferred'], $heard);
    }

    /** Whoever holds Laravel's dispatcher keeps the flag on it, for the worker. */
    public function test_a_defer_on_the_held_dispatcher_defers_no_other_request(): void
    {
        $app = $this->boot([EarlyListeningProvider::class]);
        self::serve($app);

        $this->runParallel([
            fn () => EarlyListeningProvider::$held->defer(fn () => delay(20)),
            function () use ($app) {
                delay(5);
                $app->make('events')->dispatch('plain');
                $this->assertSame(['plain'], EarlyListeningProvider::$heard);
            },
        ]);

        $this->assertSame(['plain'], EarlyListeningProvider::$heard);
    }

    public function test_a_clone_of_the_dispatcher_listens_alone(): void
    {
        $app = $this->boot([EarlyListeningProvider::class]);
        $clone = clone $app->make('events');
        $clone->listen('of the clone', fn () => null);

        $this->assertTrue($clone->hasListeners('plain'));
        $this->assertFalse($app->make('events')->hasListeners('of the clone'));
        $this->assertFalse(EarlyListeningProvider::$held->hasListeners('of the clone'));
    }

    /** A property a Laravel upgrade adds to the dispatcher has to be adopted as well. */
    public function test_every_property_of_laravels_dispatcher_is_adopted(): void
    {
        $properties = array_filter(
            (new ReflectionClass(Dispatcher::class))->getProperties(),
            static fn (\ReflectionProperty $property) => ! $property->isStatic() && $property->getName() !== 'container',
        );

        $this->assertEqualsCanonicalizing(
            array_map(static fn (\ReflectionProperty $property) => $property->getName(), $properties),
            (new ReflectionClass(AsyncDispatcher::class))->getConstant('STATE'),
        );
    }
}

class EarlyListeningProvider extends ServiceProvider
{
    /** @var list<string> */
    public static array $heard;

    public static Dispatcher $held;

    public function register(): void
    {
        self::$held = $this->app->make(DispatcherContract::class);
        $this->app->make('events')->listen('plain', fn () => self::$heard[] = 'plain');
        $this->app->make('events')->listen('wild.*', fn (string $event) => self::$heard[] = $event);
        $this->app->make('events')->listen(JobProcessing::class, fn () => self::$heard[] = 'job');
        Event::listen('by facade', fn () => self::$heard[] = 'by facade');
        $this->app->rebinding('events', static fn () => null);

        $listen = fn (Dispatcher $events) => $events->listen('resolving', fn () => self::$heard[] = 'resolving');
        // The way of a package that cannot know whether the dispatcher is there yet.
        $this->app->resolving('events', $listen);
        $listen(self::$held);
    }
}

class OwnResolversProvider extends ServiceProvider
{
    /** @var list<string> */
    public static array $used;

    public function register(): void
    {
        self::$used = [];
        $this->app->make('events')
            ->setQueueResolver(function () {
                self::$used[] = 'queue';

                return new RecordingQueue();
            })
            ->setTransactionManagerResolver(fn () => new class {
                public function addCallback(callable $callback): void
                {
                    OwnResolversProvider::$used[] = 'transactions';
                }
            });
    }
}

class RecordingQueue implements QueueFactory
{
    public int $pushed = 0;

    public function connection($name = null)
    {
        return $this;
    }

    public function pushOn($queue, $job): void
    {
        $this->pushed++;
    }

    public function __call(string $method, array $arguments): mixed
    {
        $this->pushed += (int) str_starts_with($method, 'push');

        return null;
    }
}

class QueuedListener implements ShouldQueue
{
    public function handle(): void
    {
    }
}

class AfterCommitEvent implements ShouldDispatchAfterCommit
{
}
