<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Drives {@see tests/e2e/run_shutdown_cleanup.php}: a background coroutine that uses the
 * application in its cleanup, after the main scope is gone.
 */
class ShutdownCleanupE2ETest extends TestCase
{
    public function test_the_application_answers_a_cleanup_after_the_main_scope(): void
    {
        $runner = __DIR__ . '/e2e/run_shutdown_cleanup.php';

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $lines, $code);
        $output = implode("\n", $lines);

        $this->assertSame(0, $code, "e2e runner exited non-zero:\n{$output}");
        $this->assertStringContainsString('E2E: 0 failed', $output, $output);
    }
}
