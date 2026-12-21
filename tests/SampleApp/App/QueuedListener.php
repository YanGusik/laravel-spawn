<?php

namespace Spawn\Laravel\Tests\SampleApp\App;

use Illuminate\Contracts\Queue\ShouldQueue;

class QueuedListener implements ShouldQueue
{
    public function handle(OrderPlaced $event): void
    {
    }
}
