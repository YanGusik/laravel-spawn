<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Runs the suite of the application in tests/SampleApp, whose test case uses RunsAsWorker, as that application would:
 * in a PHPUnit process of its own.
 */
class WorkerModeSuiteTest extends TestCase
{
    private string $temporary;

    protected function setUp(): void
    {
        $this->temporary = sys_get_temp_dir().'/spawn-worker-mode-'.bin2hex(random_bytes(6));
        mkdir($this->temporary);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->temporary);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function databases(): array
    {
        return ['SQLite in memory' => ['memory'], 'SQLite in a file' => ['file'], 'MySQL' => ['mysql']];
    }

    #[DataProvider('databases')]
    public function test_a_sound_application_passes_as_a_worker(string $database): void
    {
        [$code, $output] = $this->runSuite('Feature', $this->environmentFor($database));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('OK (', $output);
    }

    /**
     * The packages the mode adapts are optional: an application has them only if it asked for them.
     */
    public function test_an_application_without_the_adapted_packages_passes_as_a_worker(): void
    {
        [$code, $output] = $this->runSuite(
            'Feature',
            arguments: '--bootstrap tests/SampleApp/without-optional-packages.php',
        );

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('OK (', $output);
    }

    #[TestWith(['file'])]
    #[TestWith(['mysql'])]
    public function test_truncation_lets_a_spawned_coroutine_see_the_rows_of_the_test(string $database): void
    {
        [$code, $output] = $this->runSuite('Truncation', $this->environmentFor($database));

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('OK (2 tests', $output);
    }

    /**
     * What the mode is for: the same tests of the same routes, green in the ordinary mode and red in a worker.
     */
    public function test_defects_of_worker_mode_fail_only_as_a_worker(): void
    {
        [$code, $output] = $this->runSuite('Defects', ['ASYNC_TEST_WORKER' => 'false']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('OK (8 tests', $output);

        [$code, $output] = $this->runSuite('Defects');
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Tests: 8, Assertions: 11, Failures: 8.', $output);
        $this->assertStringContainsString("CurrentUser holds the per-request 'auth' in ->auth", $output);
        $this->assertStringContainsString("KeptUser holds the per-request 'user' in ->user", $output);
    }

    /**
     * The tests of the sample are ordinary Laravel tests: those that do not assert a difference pass in both modes.
     */
    public function test_the_same_suite_passes_in_the_ordinary_mode(): void
    {
        [$code, $output] = $this->runSuite('Feature', ['ASYNC_TEST_WORKER' => 'false'], '--exclude-group worker');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('OK (', $output);
    }

    /**
     * @return array<string, string>
     */
    private function environmentFor(string $database): array
    {
        if ($database === 'memory') {
            return [];
        }

        if ($database === 'file') {
            touch($file = "$this->temporary/database.sqlite");

            return ['DB_DATABASE' => $file];
        }

        $dsn = getenv('SPAWN_TEST_MYSQL_DSN');

        if ($dsn === false || ! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('needs SPAWN_TEST_MYSQL_DSN and pdo_mysql');
        }

        preg_match_all('/(\w+)=([^;]+)/', $dsn, $parts);
        $dsn = array_combine($parts[1], $parts[2]);

        return [
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $dsn['host'],
            'DB_PORT' => $dsn['port'] ?? '3306',
            'DB_DATABASE' => $dsn['dbname'],
            'DB_USERNAME' => (string) getenv('SPAWN_TEST_MYSQL_USER'),
            'DB_PASSWORD' => (string) getenv('SPAWN_TEST_MYSQL_PASSWORD'),
        ];
    }

    /**
     * @param  array<string, string>  $environment
     * @return array{int, string} the exit code and the output
     */
    private function runSuite(string $suite, array $environment = [], string $arguments = ''): array
    {
        $variables = '';

        foreach (['TMPDIR' => $this->temporary] + $environment as $name => $value) {
            $variables .= $name.'='.escapeshellarg($value).' ';
        }

        $root = dirname(__DIR__);

        exec('cd '.escapeshellarg($root).' && '.$variables.escapeshellarg(PHP_BINARY)
            ." vendor/bin/phpunit --colors=never -c tests/SampleApp --testsuite $suite $arguments 2>&1", $lines, $code);

        return [$code, implode("\n", $lines)];
    }
}
