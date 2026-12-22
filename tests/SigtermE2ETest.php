<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Drives {@see tests/e2e/run_sigterm.php}: `artisan async:serve` with two workers, stopped
 * with SIGTERM, exits 0 and reports no failed stop. SIGQUIT is what `docker stop` sends a
 * container of the TrueAsync images, which name it as their STOPSIGNAL.
 */
class SigtermE2ETest extends TestCase
{
    public function test_a_pool_stopped_with_sigterm_exits_cleanly(): void
    {
        if (!class_exists(\TrueAsync\HttpServer::class)) {
            $this->markTestSkipped('The true_async_server extension is not loaded.');
        }

        $this->assertStopsCleanly('SIGTERM', 'serve');
    }

    #[TestWith(['serve'])]
    #[TestWith(['dev'])]
    public function test_sigquit_stops_a_server_as_sigterm_does(string $server): void
    {
        if ($server === 'serve' && !class_exists(\TrueAsync\HttpServer::class)) {
            $this->markTestSkipped('The true_async_server extension is not loaded.');
        }

        $this->assertStopsCleanly('SIGQUIT', $server);
    }

    private function assertStopsCleanly(string $signal, string $server): void
    {
        $runner = __DIR__ . '/e2e/run_sigterm.php';

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . " {$signal} {$server} 2>&1", $lines, $code);
        $output = implode("\n", $lines);

        $this->assertSame(0, $code, "e2e runner exited non-zero:\n{$output}");
        $this->assertStringContainsString('0 failed', $output, $output);
    }
}
