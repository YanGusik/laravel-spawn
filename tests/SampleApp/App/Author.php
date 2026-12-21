<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Contracts\Auth\Factory;

/** Per-request, and built with another per-request service inside. */
class Author
{
    public string $prefix = '';

    public function __construct(private readonly Factory $auth)
    {
    }

    public function name(): string
    {
        return $this->prefix.($this->auth->guard()->user()?->name ?? 'nobody');
    }
}
