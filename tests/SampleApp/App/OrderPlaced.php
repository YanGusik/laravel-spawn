<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

class OrderPlaced
{
    public function __construct(public readonly int $orderId)
    {
    }
}
