<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Truncation;

use Illuminate\Foundation\Testing\DatabaseTruncation;
use PHPUnit\Framework\Attributes\TestWith;
use Spawn\Laravel\Tests\SampleApp\App\Order;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

/** Without a transaction of the test, a coroutine the request spawns sees its rows. Not for a :memory: database. */
class TruncationTest extends TestCase
{
    use DatabaseTruncation;

    #[TestWith(['book'])]
    #[TestWith(['pen'])]
    public function test_a_spawned_coroutine_sees_the_rows_of_the_test(string $item): void
    {
        Order::create(['item' => $item]);

        $this->get('/spawn/orders')->assertSee('1');
        $this->getJson('/orders')->assertExactJson([$item]);
    }
}
