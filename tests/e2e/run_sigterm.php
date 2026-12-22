<?php

/**
 * Shutdown-signal end-to-end runner: `artisan async:serve` with two workers, or `async:dev`,
 * stopped the way a container stops it.
 *
 * Usage: php run_sigterm.php [SIGTERM|SIGQUIT] [serve|dev]
 *
 * Pool mode stops by stop() waiting for the workers; start() then returns, the command exits,
 * and the runtime's graceful shutdown cancels what is still queued, the signal coroutine
 * included. That cancellation must not be reported as a failed stop.
 *
 * The bench application's artisan reads vendor/ from its own base path, so a link to the
 * package's vendor/ is made for the run when there is none.
 *
 * Exits 0 if all checks pass, 1 otherwise. Run directly, or via SigtermE2ETest.
 */

$root   = dirname(__DIR__, 2);
$bench  = "{$root}/tests/bench";
$link   = "{$bench}/vendor";
$port   = 8414;
$signal = $argv[1] ?? 'SIGTERM';
$dev    = ($argv[2] ?? 'serve') === 'dev';

if (!file_exists($link)) {
    symlink('../../vendor', $link);
}

// A link left by a run that was killed is removed too; .gitignore keeps it out of commits.
register_shutdown_function(static function () use ($link): void {
    if (is_link($link) && readlink($link) === '../../vendor') {
        @unlink($link);
    }
});

$process = proc_open(
    [PHP_BINARY, "{$bench}/artisan", $dev ? 'async:dev' : 'async:serve', '--host=127.0.0.1', "--port={$port}",
        ...($dev ? [] : ['--workers=2'])],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes
);

$pass = 0; $fail = 0;
$check = static function (string $name, bool $ok, mixed $seen = null) use (&$pass, &$fail): void {
    echo ($ok ? 'PASS' : 'FAIL') . " — {$name}" . ($ok ? '' : ' (seen: ' . json_encode($seen) . ')') . "\n";
    $ok ? $pass++ : $fail++;
};

$up = false;
for ($i = 0; $i < 100 && !$up; $i++) {
    $fp = @stream_socket_client("tcp://127.0.0.1:{$port}", $en, $es, 0.2);
    if ($fp) { fclose($fp); $up = true; } else { usleep(100_000); }
}

$check('the server accepts connections', $up);

proc_terminate($process, constant($signal));

// Read as it comes rather than to EOF: a server that does not stop must not hang the run.
stream_set_blocking($pipes[1], false);
stream_set_blocking($pipes[2], false);
$output = '';
$deadline = microtime(true) + 15;
do {
    usleep(100_000);
    $status = proc_get_status($process);
    $output .= stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
} while ($status['running'] && microtime(true) < $deadline);

if ($status['running']) {
    proc_terminate($process, SIGKILL);
}

$check('the command exits 0', !$status['running'] && $status['exitcode'] === 0, $status['exitcode']);
$check("a {$signal} stop is not reported as failed", !str_contains($output, 'graceful stop failed'), $output);

echo "\nE2E: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
