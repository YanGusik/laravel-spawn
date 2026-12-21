<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Support\Collection;

/** A per-request service: registered with scoped(). */
class Tenant
{
    public ?string $name = null;

    public function __construct(public Collection $notes = new Collection())
    {
    }
}
