<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Http\Request;

/** Per-request by its attribute alone: no provider registers it. */
#[Scoped]
class Visitor
{
    public function __construct(public readonly Request $request)
    {
    }
}
