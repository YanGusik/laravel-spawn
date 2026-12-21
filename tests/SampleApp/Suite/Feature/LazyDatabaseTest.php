<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

class LazyDatabaseTest extends TestCase
{
    use LazilyRefreshDatabase;

    public static function twice(): array
    {
        return [['first'], ['second']];
    }

    #[DataProvider('twice')]
    public function test_the_first_query_of_a_request_opens_the_transaction_of_the_test(string $item): void
    {
        $this->postJson('/orders', ['item' => $item])->assertCreated();

        $this->assertDatabaseHas('orders', ['item' => $item]);
        $this->getJson('/orders')->assertExactJson([$item]);
    }
}
