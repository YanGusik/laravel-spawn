<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Drives {@see tests/e2e/run_request_memory.php}: a request must leave nothing behind in the worker, or a busy one
 * grows until it is stopped.
 */
class RequestMemoryE2ETest extends TestCase
{
    public function test_memory_stays_flat_over_thousands_of_requests_with_opcache_on(): void
    {
        if (! function_exists('opcache_get_status')) {
            $this->markTestSkipped('needs opcache');
        }

        $command = implode(' ', array_map(escapeshellarg(...), [
            PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            // By default a file changed less than two seconds ago is not cached.
            '-d', 'opcache.file_update_protection=0',
            __DIR__.'/e2e/run_request_memory.php',
        ]));

        exec($command.' 2>&1', $lines, $code);
        $output = implode("\n", $lines);

        $this->assertSame(0, $code, $output);
        $this->assertMatchesRegularExpression('/^opcache on, (-?[\d.]+) bytes a request$/m', $output);
        preg_match('/(-?[\d.]+) bytes a request/', $output, $match);

        // Tables that double now and then are a few bytes a request; one closure or array left behind is a hundred.
        $this->assertLessThan(50, (float) $match[1], $output);
    }
}
