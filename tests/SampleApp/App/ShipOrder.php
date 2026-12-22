<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ShipOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $orderId)
    {
    }

    public function handle(): void
    {
        Order::whereKey($this->orderId)->update(['shipped' => true]);
    }
}
