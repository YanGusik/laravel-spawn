<?php

/**
 * Cleanup after the main scope is gone: a worker's application used by a background coroutine
 * that outlives the main one.
 *
 * root_context() throws from the end of the main coroutine on, so only a process that really
 * ends can show it. Each check reaches one place of the package that asks whether it runs in
 * the root context.
 *
 * The last line counts the failures. Run directly, or via ShutdownCleanupE2ETest.
 */

use Illuminate\Http\Request;
use Spawn\Laravel\Foundation\WorkerBootstrap;
use Spawn\Laravel\Inertia\AsyncResponseFactory;

use function Async\delay;

require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../bench/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$app['config']->set('async.diagnostics', true);

$inertia = new AsyncResponseFactory();
$inertia->bootCompleted();

WorkerBootstrap::run($app);
$app['router']->get('/late', fn () => 'late');

$checks = [
    'config()->set()'                  => fn () => config()->set('late.key', 'v') ?? config('late.key') === 'v',
    'a per-request service'            => fn () => $app->make('url') instanceof \Illuminate\Routing\UrlGenerator,
    "instance('request')"              => fn () => $app->instance('request', Request::create('/late')) instanceof Request,
    'instance() of a transient service' => fn () => $app->instance('late.service', new \stdClass()) instanceof \stdClass,
    'forgetInstance()'                 => fn () => $app->forgetInstance('late.service') ?? true,
    'terminating()'                    => fn () => $app->terminating(static fn () => null) === $app,
    'a route dispatch'                 => fn () => $app['router']->dispatch(Request::create('/late'))->getContent() === 'late',
    'a view'                           => fn () => str_contains(view('load.partials.aside', ['token' => 'late-token', 'url' => '/late'])->render(), 'late-token'),
    'Inertia::share()'                 => fn () => $inertia->share('late', 1) ?? $inertia->getShared('late') === 1,
    'a log line'                       => fn () => logger()->info('stopping') ?? true,
];

$background = new \Async\Scope();

$background->spawn(static function () use ($checks): void {
    try {
        delay(300);
    } finally {
        $failed = 0;

        try {
            \Async\root_context();
            echo "FAIL — the main scope still exists: nothing here is tested\n";
            $failed++;
        } catch (\Async\AsyncException) {
        }

        foreach ($checks as $name => $check) {
            try {
                $problem = $check() ? null : 'wrong answer';
            } catch (\Throwable $e) {
                $problem = $e::class . ': ' . $e->getMessage();
            }

            echo $problem === null ? "PASS — {$name}\n" : "FAIL — {$name} ({$problem})\n";
            $failed += $problem === null ? 0 : 1;
        }

        echo "\nE2E: {$failed} failed\n";
    }
});

delay(20);
