<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Contracts\Session\Session;

/** A singleton that keeps what the first request that asked it had. */
class KeptUser
{
    public ?User $user = null;

    public ?Session $session = null;
}
