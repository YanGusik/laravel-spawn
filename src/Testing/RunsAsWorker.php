<?php

namespace Spawn\Laravel\Testing;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Env;
use LogicException;
use Spawn\Laravel\Foundation\AsyncApplication;

/**
 * Runs an application's feature tests against the application booted as a worker, one request at a time.
 *
 * Added to the application's own test case, below Laravel's:
 *
 *     abstract class TestCase extends \Illuminate\Foundation\Testing\TestCase
 *     {
 *         use \Spawn\Laravel\Testing\RunsAsWorker;
 *     }
 *
 * `ASYNC_TEST_WORKER=false` in the environment boots the ordinary way instead, which tells a defect of worker mode
 * from any other. A shared service that keeps an object of a request fails the test, unless the test case names it in a
 * property `protected array $allowedCaptures = [SomeService::class];`.
 *
 * What a request inherits from the test, and what it does not, is {@see TestWorker}'s contract.
 */
trait RunsAsWorker
{
    private ?TestWorker $testWorker = null;

    /**
     * @throws LogicException when the application or PHP cannot run as a worker
     */
    protected function refreshApplication()
    {
        $this->stopTestWorker();

        parent::refreshApplication();

        if (! Env::get('ASYNC_TEST_WORKER', true)) {
            return;
        }

        if (! extension_loaded('true_async')) {
            throw new LogicException('Tests run in worker mode on TrueAsync PHP only, and this PHP has no true_async '
                .'extension. ASYNC_TEST_WORKER=false runs them in the ordinary mode.');
        }

        if (! $this->app instanceof AsyncApplication) {
            throw new LogicException('Tests run in worker mode only with '.AsyncApplication::class.', and '
                .'bootstrap/app.php returned '.$this->app::class.'. See "Installation" in the README of '
                .'laravel-spawn.');
        }

        $this->testWorker = TestWorker::start(
            $this->app,
            lazilyRefreshed: isset(class_uses_recursive(static::class)[LazilyRefreshDatabase::class]),
        );
    }

    /**
     * The last call Laravel's call() makes before the kernel handles the request.
     */
    protected function createTestRequest($symfonyRequest)
    {
        $request = parent::createTestRequest($symfonyRequest);

        $this->testWorker?->beginRequest($request);

        return $request;
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        try {
            $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $this->testWorker?->endRequest();
        }

        $this->failOnCaptures("$method $uri");

        return $response;
    }

    private function failOnCaptures(string $request): void
    {
        $allowed = property_exists($this, 'allowedCaptures') ? $this->allowedCaptures : [];
        $captured = array_diff_key($this->testWorker?->takeCaptures() ?? [], array_flip($allowed));
        $lines = [];

        foreach ($captured as $alias => $captures) {
            foreach ($captures as $path => $service) {
                $lines[] = "  {$alias} holds the per-request '{$service}' in ->{$path}";
            }
        }

        if ($lines !== []) {
            $this->fail("After {$request}, a shared service keeps an object of that request. In a worker it answers "
                ."every later request with it:\n".implode("\n", $lines)."\nResolve the object when it is needed, or "
                .'register the service with scoped(). A service that is right to keep it goes into $allowedCaptures '
                .'of the test case.');
        }
    }

    /**
     * A redirect is followed by a request of its own, which starts once the one that answered it has ended.
     */
    protected function followRedirects($response)
    {
        $this->testWorker?->endRequest();

        return parent::followRedirects($response);
    }

    /**
     * The last step of Laravel's tearDown(), after everything that still needs the application.
     */
    protected function flushState(): void
    {
        parent::flushState();

        $this->stopTestWorker();
    }

    private function stopTestWorker(): void
    {
        $this->testWorker?->stop();
        $this->testWorker = null;
    }
}
