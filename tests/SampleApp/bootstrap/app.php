<?php

use Illuminate\Foundation\Configuration\Middleware;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Tests\SampleApp\App\AppServiceProvider;

// Everything the application writes goes to the system's temporary directory, one per process.
$writable = sys_get_temp_dir().'/spawn-sample-app-'.getmypid();

foreach (['framework/views', 'framework/cache/data', 'framework/sessions', 'logs'] as $directory) {
    is_dir("$writable/$directory") || mkdir("$writable/$directory", 0777, true);
}

foreach (['SERVICES', 'PACKAGES', 'CONFIG', 'ROUTES', 'EVENTS'] as $manifest) {
    $_ENV["APP_{$manifest}_CACHE"] = "$writable/".strtolower($manifest).'.php';
}

return AsyncApplication::configure(basePath: dirname(__DIR__))
    ->withProviders([AsyncServiceProvider::class, AppServiceProvider::class])
    ->withRouting(web: __DIR__.'/../routes/web.php')
    ->withMiddleware(fn (Middleware $middleware) => $middleware->redirectGuestsTo('/login'))
    ->withExceptions()
    ->create()
    ->useStoragePath($writable);
