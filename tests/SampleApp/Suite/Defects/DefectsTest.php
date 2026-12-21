<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Defects;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Spawn\Laravel\Tests\SampleApp\App\CurrentUser;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

/** Correct tests of routes that break in a worker: they pass in the ordinary mode and fail in worker mode. */
class DefectsTest extends TestCase
{
    use RefreshDatabase;

    protected array $allowedCaptures = [];

    public function test_a_singleton_that_captured_the_auth_manager(): void
    {
        // Named, so that the second answer is what fails here.
        $this->allowedCaptures = [CurrentUser::class];

        $this->actingAs($this->user('ann'))->get('/broken/whoami')->assertSee('ann');
        $this->actingAs($this->user('bob'))->get('/broken/whoami')->assertSee('bob');
    }

    /** One request gives the right answer in both modes; what the singleton kept gives the defect away. */
    public function test_a_singleton_that_captured_the_auth_manager_in_a_single_request(): void
    {
        $this->actingAs($this->user('ann'))->get('/broken/whoami')->assertSee('ann');
    }

    public function test_a_singleton_that_captured_the_auth_manager_in_a_request_that_threw(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(\RuntimeException::class);

        $this->actingAs($this->user('ann'))->get('/broken/whoami/fail');
    }

    public function test_a_singleton_that_kept_the_user(): void
    {
        $this->actingAs($this->user('ann'))->get('/broken/kept-user')->assertSee('ann');
    }

    public function test_a_singleton_a_request_replaced_with_an_object_of_its_own(): void
    {
        $this->get('/broken/replaced')->assertOk();
    }

    public function test_a_singleton_that_kept_the_session(): void
    {
        $this->get('/broken/kept-session')->assertOk();
    }

    public function test_a_singleton_that_is_the_user(): void
    {
        $this->actingAs($this->user('ann'))->get('/broken/current-user')->assertSee('ann');
    }

    public function test_a_transaction_nobody_committed(): void
    {
        $this->post('/broken/orders', ['item' => 'book'])->assertOk();

        $this->assertDatabaseHas('orders', ['item' => 'book']);
    }
}
