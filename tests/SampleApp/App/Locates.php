<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Container\Attributes\Bind;
use Illuminate\Container\Attributes\Scoped;

/** Bound and per-request by its attributes alone: no provider registers it. */
#[Bind(Locator::class)]
#[Scoped]
interface Locates
{
}
