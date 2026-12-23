<?php

namespace Spawn\Laravel\Tests;

use Closure;
use Illuminate\Config\Repository;
use Spawn\Laravel\Foundation\AsyncApplication;
use stdClass;

use function Async\suspend;

/**
 * The container keeps the parameters given to makeWith() and the classes being built, which decide
 * the contextual bindings, in two stacks of its own. A dependency that suspends while it is built
 * must not have the rest of the object built from the parameters or the bindings of another request.
 */
class ContainerBuildIsolationTest extends AsyncTestCase
{
    private function container(): AsyncApplication
    {
        $app = new AsyncApplication(sys_get_temp_dir());
        $app->instance('config', new Repository(['async' => ['scoped_services' => []]]));

        return $app;
    }

    public function test_parameters_of_one_request_do_not_reach_an_object_another_is_building(): void
    {
        $app = $this->container();
        $app->enableAsyncMode();

        $customers = $this->bothInsideTheirBuild($app, [
            'a' => static fn () => $app->makeWith(CustomerReport::class, ['customer' => 'a'])->customer,
            'b' => static fn () => $app->makeWith(CustomerReport::class, ['customer' => 'b'])->customer,
        ]);

        $this->assertSame(['a' => 'a', 'b' => 'b'], $customers);
    }

    public function test_a_contextual_binding_is_the_one_of_the_class_this_request_builds(): void
    {
        $app = $this->container();
        $app->when(InvoiceExport::class)->needs('$disk')->give('invoices');
        $app->when(AvatarExport::class)->needs('$disk')->give('avatars');
        $app->enableAsyncMode();

        $disks = $this->bothInsideTheirBuild($app, [
            'invoice' => static fn () => $app->make(InvoiceExport::class)->disk,
            'avatar' => static fn () => $app->make(AvatarExport::class)->disk,
        ]);

        $this->assertSame(['invoice' => 'invoices', 'avatar' => 'avatars'], $disks);
    }

    /** The parameters are not the only thing a factory sees: Laravel hands them to it as they were given. */
    public function test_a_factory_that_suspends_builds_the_next_object_from_its_own_parameters(): void
    {
        $app = $this->container();
        $app->bind('report', static function ($app, array $parameters) {
            $app->make(SlowDependency::class);

            return [$parameters['customer'], $app->currentlyResolving() !== null];
        });
        $app->enableAsyncMode();

        $reports = $this->bothInsideTheirBuild($app, [
            'a' => static fn () => [$app->makeWith('report', ['customer' => 'a']), $app->currentlyResolving()],
            'b' => static fn () => [$app->makeWith('report', ['customer' => 'b']), $app->currentlyResolving()],
        ]);

        $this->assertSame(['a' => [['a', true], null], 'b' => [['b', true], null]], $reports);
    }

    public function test_outside_async_mode_nesting_is_laravels(): void
    {
        $app = $this->container();
        $app->bind(SlowDependency::class, static fn () => new SlowDependency());
        $app->when(InvoiceExport::class)->needs('$disk')->give('invoices');
        $app->bind('nested', static fn ($app, array $parameters) => [
            $app->make(InvoiceExport::class)->disk,
            $app->makeWith(CustomerReport::class, ['customer' => 'inner'])->customer,
            $parameters['customer'],
        ]);

        $this->assertSame(['invoices', 'inner', 'outer'], $app->makeWith('nested', ['customer' => 'outer']));
        $this->assertNull($app->currentlyResolving());
    }

    public function test_flush_empties_the_stacks_of_a_build_it_interrupts(): void
    {
        $app = $this->container();
        $app->enableAsyncMode();
        $app->bind('flushed', static function ($app) {
            $app->flush();

            return $app->currentlyResolving();
        });

        $this->assertNull($this->inRequest(static fn () => $app->make('flushed')));
    }

    /**
     * Run two builds that each make a {@see SlowDependency}. The first waits inside it until the
     * second is inside too, then finishes while the second still waits: two builds that end in the
     * order they began, where one stack for both would hand each the top the other left.
     *
     * @param  array<string, Closure>  $builds
     * @return array<string, mixed>
     */
    private function bothInsideTheirBuild(AsyncApplication $app, array $builds): array
    {
        $gate = new stdClass();
        $gate->inside = 0;
        $gate->finished = 0;

        $app->bind(SlowDependency::class, static function () use ($gate) {
            $first = ++$gate->inside === 1;

            while ($first ? $gate->inside < 2 : $gate->finished < 1) {
                suspend();
            }

            return new SlowDependency();
        });

        return $this->runParallel(array_map(static fn (Closure $build) => static function () use ($gate, $build) {
            try {
                return $build();
            } finally {
                $gate->finished++;
            }
        }, $builds));
    }
}

final class SlowDependency
{
}

final class CustomerReport
{
    public function __construct(SlowDependency $slow, public string $customer)
    {
    }
}

final class InvoiceExport
{
    public function __construct(SlowDependency $slow, public string $disk)
    {
    }
}

final class AvatarExport
{
    public function __construct(SlowDependency $slow, public string $disk)
    {
    }
}
