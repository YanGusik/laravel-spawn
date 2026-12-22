<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\RequestContext;

/**
 * A finished request leaves nothing of itself in the worker's factories.
 *
 * The context of a request holds the request, and that the files uploaded with it. A factory
 * that remembers the last context it was asked in keeps an uploaded document on the disk of an
 * idle worker for as long as nobody else asks.
 */
class FactoryRetentionTest extends AsyncTestCase
{
    use RendersTemplates;

    /**
     * @return array<string, array{\Closure(AsyncApplication): void, \Closure(AsyncApplication): bool}>
     *   what a request does with a factory, and whether it finds what an earlier one did
     */
    public static function factories(): array
    {
        return [
            'view' => [
                static fn (AsyncApplication $app) => $app->make('view')->startSection('title', 'left open'),
                static fn (AsyncApplication $app): bool => $app->make('view')->hasSection('title'),
            ],
            'http client' => [
                static fn (AsyncApplication $app) => $app->make(\Illuminate\Http\Client\Factory::class)->preventStrayRequests(),
                static fn (AsyncApplication $app): bool => $app->make(\Illuminate\Http\Client\Factory::class)->preventingStrayRequests(),
            ],
            'process' => [
                static fn (AsyncApplication $app) => $app->make(\Illuminate\Process\Factory::class)->preventStrayProcesses(),
                static fn (AsyncApplication $app): bool => $app->make(\Illuminate\Process\Factory::class)->preventingStrayProcesses(),
            ],
        ];
    }

    #[DataProvider('factories')]
    public function test_the_context_of_a_finished_request_is_released(\Closure $use): void
    {
        $app = $this->rendering([]);

        $context = $this->inRequest(function () use ($app, $use): \WeakReference {
            $use($app);

            return \WeakReference::create(RequestContext::current());
        });

        $this->assertNull($context->get());
    }

    /**
     * PHP gives the handle of a freed context to the next one, so a factory that told contexts
     * apart by handle would take the next request for the last.
     */
    #[DataProvider('factories')]
    public function test_a_context_that_takes_the_handle_of_a_freed_one_starts_empty(\Closure $use, \Closure $seen): void
    {
        $app     = $this->rendering([]);
        $handles = [];
        $reused  = 0;

        for ($i = 0; $i < 20; $i++) {
            [$handle, $found] = $this->inRequest(function () use ($app, $use, $seen): array {
                $found = $seen($app);
                $use($app);

                return [spl_object_id(RequestContext::current()), $found];
            });

            $this->assertFalse($found, 'a request found the state of an earlier one');

            $reused += isset($handles[$handle]) ? 1 : 0;
            $handles[$handle] = true;
        }

        $this->assertGreaterThan(0, $reused, 'no handle was reused, so this proves nothing');
    }
}
