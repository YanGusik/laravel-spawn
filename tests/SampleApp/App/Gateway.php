<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

class Gateway
{
    public function charge(int $amount): string
    {
        return "charged $amount";
    }
}
