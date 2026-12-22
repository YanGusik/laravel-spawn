<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Auth\AuthManager;

/** Holds the auth manager it was built with. Harmless under php-fpm, and wrong as a singleton of a worker. */
class CurrentUser
{
    public function __construct(private readonly AuthManager $auth)
    {
    }

    public function name(): ?string
    {
        return $this->auth->user()?->name;
    }
}
