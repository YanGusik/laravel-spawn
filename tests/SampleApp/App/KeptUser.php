<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

/** A singleton that answers with the user of the first request that asked it. */
class KeptUser
{
    public ?User $user = null;
}
