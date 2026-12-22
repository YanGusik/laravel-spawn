<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Http\Request;

class Locator implements Locates
{
    public function __construct(public readonly Request $request)
    {
    }
}
