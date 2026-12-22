<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\View\Component;
use Illuminate\View\ViewServiceProvider;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;

/**
 * A worker that renders templates written by the test, with no compiled file yet.
 */
trait RendersTemplates
{
    private string $views;

    protected function setUp(): void
    {
        parent::setUp();

        $this->views = sys_get_temp_dir().'/spawn-views-'.bin2hex(random_bytes(6));
        mkdir($this->views.'/compiled', 0777, true);

        Component::forgetFactory();
        Component::flushCache();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->deleteDirectory($this->views);

        Component::forgetFactory();
        Component::flushCache();
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $templates  source by view name
     * @param  ?callable(AsyncApplication): void  $boot  what the application's providers do
     * @param  list<class-string>  $providers  more providers, registered before the package's
     */
    private function rendering(
        array $templates,
        ?callable $boot = null,
        array $providers = [],
        ?Filesystem $files = null,
    ): AsyncApplication {
        foreach ($templates as $name => $source) {
            $file = $this->views.'/'.str_replace('.', '/', $name).'.blade.php';

            @mkdir(dirname($file), 0777, true);
            file_put_contents($file, $source);
        }

        $app = new AsyncApplication(sys_get_temp_dir());

        $app->instance('files', $files ?? new Filesystem());
        $app->instance('config', new Repository([
            'app'   => ['name' => 'Acme', 'url' => 'https://acme.test'],
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
            'mail'  => ['default' => 'array', 'mailers' => ['array' => ['transport' => 'array']]],
            'view'  => ['paths' => [$this->views], 'compiled' => $this->views.'/compiled'],
        ]));

        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        $app->register(EventServiceProvider::class);
        $app->register(ViewServiceProvider::class);

        foreach ($providers as $provider) {
            $app->register($provider);
        }

        $app->register(AsyncServiceProvider::class);

        if ($boot !== null) {
            $boot($app);
        }

        $app->boot();
        WorkerBootstrap::run($app);

        return $app;
    }
}
