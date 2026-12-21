<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Tenant::class);
        $this->app->scoped(Author::class);
        $this->app->bind(Gateway::class, fn () => throw new \LogicException('The real gateway is not for tests'));

        // The defect: one object per worker keeps the auth manager of the request that built it.
        $this->app->singleton(CurrentUser::class, fn ($app) => new CurrentUser($app['auth']));
        $this->app->singleton(KeptUser::class);
        $this->app->singleton('current_user', fn () => Auth::user());

        $this->app->make('config')->set('auth.providers.users.model', User::class);
    }

    public function boot(): void
    {
        RateLimiter::for('login', fn () => Limit::perMinute(3));
    }
}
