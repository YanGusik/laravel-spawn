<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Spawn\Laravel\Tests\SampleApp\App\Order;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

class DatabaseTest extends TestCase
{
    use RefreshDatabase;

    public static function twice(): array
    {
        return [['first'], ['second']];
    }

    /** The second run finds the table empty only if the first one's rows were rolled back. */
    #[DataProvider('twice')]
    public function test_rows_cross_between_the_test_and_the_request_and_not_between_tests(string $item): void
    {
        Order::create(['item' => $item]);

        $this->getJson('/orders')->assertExactJson([$item]);
        $this->postJson('/orders', ['item' => 'by request'])->assertCreated();
        $this->assertDatabaseCount('orders', 2);
        $this->assertDatabaseHas('orders', ['item' => 'by request', 'shipped' => true]);
        $this->getJson('/orders')->assertExactJson([$item, 'by request']);
    }

    public function test_the_query_log_covers_the_requests(): void
    {
        DB::enableQueryLog();

        $this->getJson('/orders');
        $this->getJson('/orders');

        $this->assertCount(2, DB::getQueryLog());
    }
}
