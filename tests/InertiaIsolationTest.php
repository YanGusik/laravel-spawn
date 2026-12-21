<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Inertia\ResponseFactory;

use function Async\delay;

class InertiaIsolationTest extends AsyncTestCase
{
    private function makeFactory(string $class = ResponseFactory::class): ResponseFactory
    {
        // Inertia asks its DevTools whether to record on every share(), and DevTools
        // reads the configuration, so the factory needs a container behind it.
        // Recording stays off: these tests are about per-coroutine state, and the
        // recorder is a container singleton that would add shared state of its own.
        $app = $this->createApp();
        $app->singleton('config', fn () => new Repository([
            'inertia' => ['devtools' => ['enabled' => false]],
        ]));

        // Inertia runs a version closure through the App facade.
        \Illuminate\Support\Facades\Facade::setFacadeApplication($app);

        return new $class();
    }

    // ── Stock ResponseFactory: prove the bugs ──

    public function test_stock_factory_shared_props_leak(): void
    {
        $factory = $this->makeFactory();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->share(['user' => 'Alice']);
                delay(200);
                return $factory->getShared();
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->share(['user' => 'Bob']);
                return $factory->getShared();
            },
        ]);

        // BUG: A shared user=Alice, but B overwrote it.
        // A sees both users merged, or just Bob's.
        $this->assertEquals('Bob', $results['a']['user'],
            'BUG: coroutine A sees coroutine B\'s shared props');
    }

    public function test_stock_factory_shared_props_accumulate(): void
    {
        $factory = $this->makeFactory();

        // Simulate two sequential "requests" on the same singleton
        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->share(['flash' => 'Success!']);
                delay(200);
                return $factory->getShared();
            },
            'b' => function () use ($factory) {
                delay(250);
                // B runs after A, but the singleton still has A's shared data
                $factory->share(['theme' => 'dark']);
                return $factory->getShared();
            },
        ]);

        // BUG: B sees A's flash message — data accumulates in singleton
        $this->assertArrayHasKey('flash', $results['b'],
            'BUG: coroutine B sees coroutine A\'s leftover shared props');
    }

    public function test_stock_factory_root_view_leaks(): void
    {
        $factory = $this->makeFactory();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->setRootView('app');
                delay(200);
                $ref = new \ReflectionProperty($factory, 'rootView');
                return $ref->getValue($factory);
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->setRootView('admin');
                $ref = new \ReflectionProperty($factory, 'rootView');
                return $ref->getValue($factory);
            },
        ]);

        // BUG: A set rootView to 'app', but B changed it to 'admin'
        $this->assertEquals('admin', $results['a'],
            'BUG: coroutine A sees coroutine B\'s root view');
    }

    public function test_stock_factory_version_leaks(): void
    {
        $factory = $this->makeFactory();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->version('v1');
                delay(200);
                $ref = new \ReflectionProperty($factory, 'version');
                return $ref->getValue($factory);
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->version('v2');
                $ref = new \ReflectionProperty($factory, 'version');
                return $ref->getValue($factory);
            },
        ]);

        $this->assertEquals('v2', $results['a'],
            'BUG: coroutine A sees coroutine B\'s version');
    }

    // ── AsyncResponseFactory: prove the fix ──

    public function test_async_factory_shared_props_isolated(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->share(['user' => 'Alice']);
                delay(200);
                return $factory->getShared();
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->share(['user' => 'Bob']);
                return $factory->getShared();
            },
        ]);

        $this->assertEquals('Alice', $results['a']['user'], 'A must see its own shared props');
        $this->assertEquals('Bob', $results['b']['user'], 'B must see its own shared props');
    }

    public function test_async_factory_shared_props_dont_accumulate(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->share(['flash' => 'Success!']);
                delay(200);
                return $factory->getShared();
            },
            'b' => function () use ($factory) {
                delay(250);
                $factory->share(['theme' => 'dark']);
                return $factory->getShared();
            },
        ]);

        $this->assertArrayNotHasKey('flash', $results['b'], 'B must not see A\'s shared props');
        $this->assertArrayHasKey('theme', $results['b'], 'B must see its own shared props');
    }

    public function test_async_factory_root_view_isolated(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->setRootView('app');
                delay(200);
                return $factory->getRootView();
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->setRootView('admin');
                return $factory->getRootView();
            },
        ]);

        $this->assertEquals('app', $results['a'], 'A must see its own root view');
        $this->assertEquals('admin', $results['b'], 'B must see its own root view');
    }

    public function test_async_factory_version_isolated(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->version('v1');
                delay(200);
                return $factory->getVersion();
            },
            'b' => function () use ($factory) {
                delay(50);
                $factory->version('v2');
                return $factory->getVersion();
            },
        ]);

        $this->assertEquals('v1', $results['a'], 'A must see its own version');
        $this->assertEquals('v2', $results['b'], 'B must see its own version');
    }

    public function test_async_factory_before_boot_behaves_as_stock(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        // bootCompleted() NOT called

        $factory->share(['key' => 'value']);
        $this->assertEquals('value', $factory->getShared('key'));

        $factory->setRootView('custom');
        $ref = new \ReflectionProperty($factory, 'rootView');
        $this->assertEquals('custom', $ref->getValue($factory));
    }

    /** An Inertia Response reads the session it is built in. */
    private function withSession(): void
    {
        app()->instance('session', new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(10)));
    }

    private static function encryptsHistory(\Inertia\Response $response): bool
    {
        return (fn () => $this->encryptHistory)->call($response);
    }

    private static function sharedPropsOf(\Inertia\Response $response): array
    {
        return (fn () => $this->sharedProps ?? $this->props)->call($response);
    }

    public function test_async_factory_keeps_what_boot_shared_and_configured(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->share('appName', 'Boot');
        $factory->encryptHistory(true);
        $factory->bootCompleted();
        $this->withSession();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->share('user', 'Ann');

                return [$factory->getShared('appName'), $factory->getShared('user'), self::encryptsHistory($factory->render('Page'))];
            },
            'b' => fn () => [$factory->getShared('appName'), $factory->getShared('user')],
        ]);

        $this->assertSame(['Boot', 'Ann', true], $results['a']);
        $this->assertSame(['Boot', null], $results['b']);
    }

    /**
     * A version closure that suspends (the stock middleware hashes the manifest file) must not
     * let a concurrent render's state into this render's Response.
     */
    public function test_async_factory_render_keeps_its_own_state_across_a_suspending_version(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->version(function () {
            delay(30);

            return 'v1';
        });
        $factory->bootCompleted();
        $this->withSession();

        $results = $this->runParallel([
            'a' => function () use ($factory) {
                $factory->encryptHistory(true);

                return self::encryptsHistory($factory->render('A'));
            },
            'b' => function () use ($factory) {
                delay(10);

                return self::encryptsHistory($factory->render('B'));
            },
        ]);

        $this->assertSame(['a' => true, 'b' => false], $results);
    }

    /**
     * Two renders that suspend inside Inertia's render(), overlapped so that the second starts
     * and suspends while the first is held.
     *
     * @param  callable(string): mixed  $render  renders one page from a suspending source
     * @return array<string, array{user: mixed, rootView: string, encrypts: bool}>
     */
    private function overlappingRenders(ResponseFactory $factory, callable $render): array
    {
        $request = fn (string $user, bool $encrypt, int $startAfter) => function () use ($factory, $render, $user, $encrypt, $startAfter) {
            delay($startAfter);
            $factory->share('user', $user);
            $factory->setRootView("root-$user");
            $factory->encryptHistory($encrypt);

            $response = $render($user);

            return [
                'user' => self::sharedPropsOf($response)['user'] ?? null,
                'rootView' => (fn () => $this->rootView)->call($response),
                'encrypts' => self::encryptsHistory($response),
            ];
        };

        return $this->runParallel([
            'ann' => $request('ann', true, 0),
            'bob' => $request('bob', false, 20),
        ]);
    }

    private const EACH_ITS_OWN = [
        'ann' => ['user' => 'ann', 'rootView' => 'root-ann', 'encrypts' => true],
        'bob' => ['user' => 'bob', 'rootView' => 'root-bob', 'encrypts' => false],
    ];

    public function test_async_factory_render_keeps_its_own_state_across_suspending_props(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();
        $this->withSession();

        $results = $this->overlappingRenders($factory, fn (string $user) => $factory->render('Page', new class implements \Illuminate\Contracts\Support\Arrayable
        {
            public function toArray(): array
            {
                delay(50);

                return ['rows' => []];
            }
        }));

        $this->assertSame(self::EACH_ITS_OWN, $results);
    }

    public function test_async_factory_render_keeps_its_own_state_across_a_suspending_component_transformer(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->transformComponentUsing(function ($component) {
            delay(50);

            return $component;
        });
        $factory->bootCompleted();
        $this->withSession();

        $this->assertSame(
            self::EACH_ITS_OWN,
            $this->overlappingRenders($factory, fn () => $factory->render('Page')),
        );
    }

    public function test_async_factory_component_transformer_belongs_to_the_request_that_set_it(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->transformComponentUsing(fn ($component) => "Boot/$component");
        $factory->bootCompleted();
        $this->withSession();

        $component = fn (\Inertia\Response $response) => (fn () => $this->component)->call($response);

        $results = $this->runParallel([
            'a' => function () use ($factory, $component) {
                $factory->transformComponentUsing(fn ($name) => "Admin/$name");
                delay(20);

                return $component($factory->render('Page'));
            },
            'b' => function () use ($factory, $component) {
                delay(10);

                return $component($factory->render('Page'));
            },
        ]);

        $this->assertSame(['a' => 'Admin/Page', 'b' => 'Boot/Page'], $results);
    }

    /** A property an Inertia upgrade adds must not stay in the object every request shares. */
    public function test_no_property_of_the_stock_factory_stays_in_the_worker(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->bootCompleted();
        $names = [];

        foreach ((new \ReflectionClass(ResponseFactory::class))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $this->assertFalse($property->isPrivate(), "the adapter cannot move the private \${$property->getName()}");
            $names[] = $property->getName();
        }

        $this->assertContains('sharedProps', $names);
        $this->assertSame([], array_values(array_filter(
            array_keys((array) $factory),
            fn (string $key): bool => in_array(str_replace("\0*\0", '', $key), $names, true),
        )));
    }

    public function test_what_a_request_sets_does_not_reach_a_later_request(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->share('page.title', 'Boot');
        $factory->bootCompleted();

        $this->inRequest(function () use ($factory) {
            $factory->share('page.title', 'Changed');
            $factory->share('page.user', 'Ann');
            $factory->setRootView('admin');
        });

        $this->assertSame(
            [['page' => ['title' => 'Boot']], 'app'],
            $this->inRequest(fn () => [$factory->getShared(), $factory->getRootView()]),
        );
    }

    public function test_a_write_from_worker_code_outside_requests_stays_out_of_requests(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $factory->share('appName', 'Boot');
        $factory->bootCompleted();

        // A timer a provider starts at boot runs in the root context, as this test does.
        $factory->share('report', 'for the owner');

        $this->assertSame('for the owner', $factory->getShared('report'));
        $this->assertSame(['appName' => 'Boot'], $this->inRequest(fn () => $factory->getShared()));
    }

    public function test_a_subclass_with_a_constructor_of_its_own_is_isolated(): void
    {
        $this->makeFactory();
        $factory = new class('tenant') extends \Spawn\Laravel\Inertia\AsyncResponseFactory
        {
            public function __construct(public readonly string $tenant)
            {
            }
        };
        $factory->share('appName', 'Boot');
        $factory->bootCompleted();
        $factory->bootCompleted();

        $this->inRequest(fn () => $factory->share('user', 'Ann'));

        $this->assertSame(['appName' => 'Boot'], $this->inRequest(fn () => $factory->getShared()));
    }

    /**
     * A scroll prop keeps the page it resolved in itself.
     */
    public function test_a_scroll_prop_configured_at_boot_resolves_anew_in_each_request(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $calls = new \ArrayObject();
        $scroll = fn () => $factory->scroll(function () use ($calls): string {
            $calls->append(true);

            return 'page '.count($calls);
        });
        $factory->share('lists.feed', $scroll());
        $routeProps = ['posts' => $scroll()];
        $factory->bootCompleted();
        $this->withSession();

        $request = function () use ($factory, $routeProps): array {
            $response = $factory->render('Feed', $routeProps);

            return [
                self::sharedPropsOf($response)['lists']['feed'](),
                (fn () => $this->props)->call($response)['posts'](),
            ];
        };

        $this->assertSame(['page 1', 'page 2'], $this->inRequest($request));
        $this->assertSame(['page 3', 'page 4'], $this->inRequest($request));
    }

    /**
     * A macro may keep a value of its own on the factory, before async mode and outside it.
     */
    public function test_a_property_of_a_macro_works_without_async_mode_and_is_per_request_with_it(): void
    {
        $factory = $this->makeFactory(\Spawn\Laravel\Inertia\AsyncResponseFactory::class);
        $crumb = function (string $label): array {
            if (! isset($this->crumbs)) {
                $this->crumbs = [];
            }

            $this->crumbs[] = $label;

            return $this->crumbs;
        };

        $this->assertSame(['Home'], $crumb->call($factory, 'Home'));

        $factory->bootCompleted();

        $this->assertSame(['Home', 'Ann'], $this->inRequest(fn () => $crumb->call($factory, 'Ann')));
        $this->assertSame(['Home', 'Bob'], $this->inRequest(fn () => $crumb->call($factory, 'Bob')));
    }
}
