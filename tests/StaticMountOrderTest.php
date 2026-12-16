<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\TestCase;
use Spawn\Laravel\Server\TrueAsyncServer;

class StaticMountOrderTest extends TestCase
{
    /**
     * @param  array<int, array<string, mixed>>  $handlers
     * @return list<string>
     */
    private function orderedPrefixes(array $handlers): array
    {
        $method = new \ReflectionMethod(TrueAsyncServer::class, 'staticHandlersLongestPrefixFirst');
        $ordered = $method->invoke(null, $handlers);

        return array_map(static fn (array $handler): string => $handler['prefix'] ?? '/static/', $ordered);
    }

    public function test_longer_prefixes_come_first(): void
    {
        $this->assertSame(
            ['/assets/img/', '/assets/', '/'],
            $this->orderedPrefixes([
                ['prefix' => '/', 'root' => '/public'],
                ['prefix' => '/assets/', 'root' => '/assets'],
                ['prefix' => '/assets/img/', 'root' => '/img'],
            ])
        );
    }

    public function test_a_missing_prefix_uses_the_handler_default(): void
    {
        $this->assertSame(
            ['/well-known/acme/', '/static/', '/assets/'],
            $this->orderedPrefixes([
                ['root' => '/default'],
                ['prefix' => '/assets/', 'root' => '/assets'],
                ['prefix' => '/well-known/acme/', 'root' => '/acme'],
            ])
        );
    }

    public function test_equal_lengths_keep_their_configured_order(): void
    {
        $this->assertSame(
            ['/alpha/', '/bravo/'],
            $this->orderedPrefixes([
                ['prefix' => '/alpha/', 'root' => '/alpha'],
                ['prefix' => '/bravo/', 'root' => '/bravo'],
            ])
        );
    }
}
