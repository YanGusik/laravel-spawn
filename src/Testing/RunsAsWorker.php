<?php

namespace Spawn\Laravel\Testing;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Env;
use LogicException;
use Spawn\Laravel\Foundation\AsyncApplication;

use function Illuminate\Support\enum_value;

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
        if ($this->testWorker === null && Env::get('ASYNC_TEST_WORKER', true)) {
            throw new LogicException(static::class.' uses RunsAsWorker, and its application was not booted as a '
                .'worker: a refreshApplication() of the test case itself hides the one of the trait.');
        }

        try {
            $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        } finally {
            $this->testWorker?->endRequest();
        }

        $this->failOnCaptures($this->testWorker);

        return $response;
    }

    private function failOnCaptures(?TestWorker $worker): void
    {
        $allowed = property_exists($this, 'allowedCaptures') ? $this->allowedCaptures : [];
        $lines = [];

        foreach ($worker?->takeCaptures() ?? [] as $request => $captured) {
            foreach (array_diff_key($captured, array_flip($allowed)) as $alias => $captures) {
                foreach ($captures as $path => $service) {
                    $lines[] = "  after {$request}, {$alias} ".($path === ''
                        ? "is the '{$service}' of that request"
                        : "holds the per-request '{$service}' in ->{$path}");
                }
            }
        }

        if ($lines !== []) {
            $this->fail("A shared service keeps an object of a request. In a worker it answers every later request "
                ."with it:\n".implode("\n", $lines)."\nResolve the object when it is needed, or register the service "
                .'with scoped(). A service that is right to keep it goes into $allowedCaptures of the test case.');
        }
    }

    public function actingAsGuest($guard = null)
    {
        parent::actingAsGuest($guard);

        $this->testWorker?->signedIn((string) enum_value($guard ?? $this->app->make('auth')->getDefaultDriver()));

        return $this;
    }

    public function be($user, $guard = null)
    {
        parent::be($user, $guard);

        $this->testWorker?->signedIn((string) enum_value($guard ?? $this->app->make('auth')->getDefaultDriver()));

        return $this;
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
     * The last step of Laravel's tearDown(), after everything that still needs the application. What a request that
     * threw left captured is reported here: call() had the exception to pass on.
     */
    protected function flushState(): void
    {
        parent::flushState();

        $worker = $this->testWorker;
        $this->stopTestWorker();
        $this->failOnCaptures($worker);
    }

    private function stopTestWorker(): void
    {
        $this->testWorker?->stop();
        $this->testWorker = null;
    }
}
