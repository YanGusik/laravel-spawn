<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Cookie\CookieJar;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\TestWith;
use Spawn\Laravel\Tests\SampleApp\App\Gateway;
use Spawn\Laravel\Tests\SampleApp\App\OrderMail;
use Spawn\Laravel\Tests\SampleApp\App\OrderPlaced;
use Spawn\Laravel\Tests\SampleApp\App\QueuedListener;
use Spawn\Laravel\Tests\SampleApp\App\ShipOrder;
use Spawn\Laravel\Tests\SampleApp\App\Tenant;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

class FakesAndMocksTest extends TestCase
{
    use RefreshDatabase;

    public function test_event_queue_and_mail_fakes_record_what_requests_did(): void
    {
        Event::fake([OrderPlaced::class]);
        Queue::fake();
        Mail::fake();

        $this->postJson('/orders', ['item' => 'book'])->assertCreated();
        $this->postJson('/orders', ['item' => 'pen'])->assertCreated();

        Event::assertDispatchedTimes(OrderPlaced::class, 2);
        Queue::assertPushed(ShipOrder::class, 2);
        Mail::assertSent(OrderMail::class, 2);
    }

    public function test_http_fakes_answer_and_record_requests(): void
    {
        Http::preventStrayRequests();
        Http::fake(['weather.test/*' => Http::response(['sky' => 'clear'])]);

        $this->get('/weather')->assertSee('clear');
        $this->get('/weather')->assertSee('clear');

        Http::assertSentCount(2);
    }

    public function test_a_mock_answers_every_request(): void
    {
        $this->mock(Gateway::class)->shouldReceive('charge')->twice()->with(5)->andReturn('mocked');

        $this->get('/charge')->assertSee('mocked');
        $this->get('/charge')->assertSee('mocked');
    }

    public function test_a_replaced_per_request_service_answers_every_request(): void
    {
        $this->get('/tenant')->assertSee('none');

        $tenant = new Tenant();
        $tenant->name = 'swapped';
        $this->instance(Tenant::class, $tenant);

        $this->assertSame($tenant, app(Tenant::class));
        $this->get('/tenant')->assertSee('swapped');
        $this->get('/tenant')->assertSee('swapped');

        $this->forgetMock(Tenant::class);
        $this->get('/tenant')->assertSee('none');
    }

    public function test_a_mocked_facade_of_a_per_request_service_has_the_class_of_the_service(): void
    {
        Cookie::shouldReceive('hasQueued')->with('seen')->twice()->andReturn(true);
        Cookie::shouldReceive('getQueuedCookies')->andReturn([]);

        $this->assertInstanceOf(CookieJar::class, app('cookie'));
        $this->get('/cookie')->assertOk()->assertSee('1');
        $this->get('/cookie')->assertOk()->assertSee('1');
    }

    public function test_middleware_can_be_switched_off(): void
    {
        $this->get('/members')->assertRedirect('/login');

        $this->withoutMiddleware();

        $this->get('/members')->assertSee('members only');
        $this->get('/members')->assertSee('members only');
    }

    public function test_a_service_the_test_had_resolved_can_be_replaced_after_a_request(): void
    {
        app(Tenant::class)->name = 'resolved';
        $this->get('/tenant')->assertSee('resolved');

        $tenant = new Tenant();
        $tenant->name = 'swapped';
        $this->instance(Tenant::class, $tenant);
        $this->get('/tenant')->assertSee('swapped');

        app()->forgetInstance(Tenant::class);
        $this->get('/tenant')->assertSee('none');
    }

    #[TestWith(['bind'])]
    #[TestWith(['scoped'])]
    #[TestWith(['singleton'])]
    public function test_a_service_the_test_had_resolved_can_be_bound_anew(string $method): void
    {
        app(Tenant::class);

        app()->$method(Tenant::class, function () {
            $tenant = new Tenant();
            $tenant->name = 'bound by the test';

            return $tenant;
        });

        $this->get('/tenant')->assertSee('bound by the test');
        $this->get('/tenant')->assertSee('bound by the test');
    }

    public function test_a_service_the_test_had_resolved_can_be_extended(): void
    {
        app(Tenant::class);

        app()->extend(Tenant::class, function (Tenant $tenant) {
            $tenant->name .= 'extended';

            return $tenant;
        });

        $this->assertSame('extended', app(Tenant::class)->name);
        $this->get('/tenant')->assertContent('extended');
        $this->get('/tenant')->assertContent('extended');
    }

    public function test_a_fake_bound_by_the_test_may_record_the_user(): void
    {
        $this->app->singleton(Gateway::class, fn () => new class extends Gateway
        {
            public ?object $user = null;

            public function charge(int $amount): string
            {
                $this->user = Auth::user();

                return 'recorded';
            }
        });

        $this->actingAs($this->user('ann'))->get('/charge')->assertSee('recorded');
        $this->assertSame('ann', app(Gateway::class)->user->name);
    }

    public function test_a_queued_listener_reaches_the_queue(): void
    {
        Queue::fake();
        Event::listen(OrderPlaced::class, QueuedListener::class);

        $this->post('/orders', ['item' => 'book'])->assertCreated();

        Queue::assertPushed(CallQueuedListener::class);
    }

    public function test_the_array_cache_may_hold_the_user(): void
    {
        $this->actingAs($this->user('ann'))->get('/cached-user')->assertSee('ann');
    }

    public function test_scoped_instances_can_be_forgotten(): void
    {
        app(Tenant::class)->name = 'resolved';
        app()->forgetScopedInstances();

        $this->assertNull(app(Tenant::class)->name);
        $this->get('/tenant')->assertSee('none');
    }

    public function test_a_singleton_may_hold_a_fake_that_recorded_the_request(): void
    {
        $this->app->singleton('listener', fn ($app) => (object) ['events' => $app['events']]);
        Event::fake();
        app('listener');

        $this->get('/whoami')->assertOk();
    }

    #[TestWith(['first'])]
    #[TestWith(['second'])]
    public function test_fakes_end_with_the_test(string $sky): void
    {
        Http::assertNothingSent();
        Http::fake(['weather.test/*' => Http::response(['sky' => $sky])]);

        $this->get('/weather')->assertSee($sky);
    }
}
