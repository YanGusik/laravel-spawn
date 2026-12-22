<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Spawn\Laravel\Tests\SampleApp\App\Author;
use Spawn\Laravel\Tests\SampleApp\App\Guard;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_is_sent_to_the_login_form(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    public function test_acting_as_lasts_for_every_request_of_the_test(): void
    {
        $this->actingAs($this->user('ann'));

        $this->get('/dashboard')->assertOk()->assertSee('Hello ann');
        $this->get('/dashboard')->assertOk()->assertSee('Hello ann');
        $this->assertAuthenticated();
    }

    public function test_acting_as_another_user_replaces_the_first(): void
    {
        $this->actingAs($this->user('ann'))->get('/dashboard')->assertSee('Hello ann');
        $this->actingAs($this->user('bob'))->get('/dashboard')->assertSee('Hello bob');
        $this->actingAsGuest()->get('/dashboard')->assertRedirect('/login');
    }

    public function test_a_login_is_seen_by_the_test_and_by_the_next_request(): void
    {
        $ann = $this->user('ann');

        $this->post('/login', ['email' => 'ann@example.com', 'password' => 'secret'])->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($ann);
        $this->assertSame('ann', Auth::user()->name);
        $this->get('/dashboard')->assertSee('Hello ann');
    }

    public function test_a_logout_ends_what_acting_as_began(): void
    {
        $this->actingAs($this->user('ann'));

        $this->post('/logout')->assertRedirect('/login')->assertSessionHas('status', 'Signed out');

        $this->assertGuest();
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_the_user_a_request_left_can_be_signed_in(): void
    {
        $ann = $this->user('ann');

        $this->get("/once/$ann->id")->assertSee('ann');
        $this->actingAs(Auth::user())->get('/whoami')->assertSee('ann');
    }

    public function test_a_service_built_with_the_auth_manager_answers_for_each_request(): void
    {
        $this->assertSame('nobody', app(Author::class)->name());
        $this->actingAs($this->user('ann'))->get('/author')->assertContent('ann');

        $this->actingAs($this->user('bob'));
        $this->assertSame('bob', app(Author::class)->name());

        app(Author::class)->prefix = 'by ';
        $this->get('/author')->assertContent('by bob');
        $this->actingAs($this->user('eve'))->get('/author')->assertContent('by eve');
    }

    public function test_private_properties_of_such_a_service_written_by_the_test_reach_every_request(): void
    {
        app(Author::class)->add('book');

        $this->get('/author/items')->assertContent('book');
        app(Author::class)->add('pen');
        $this->get('/author/items')->assertContent('book,pen');
    }

    public function test_a_list_the_test_empties_does_not_end_what_else_it_wrote(): void
    {
        app(Author::class)->prefix = 'by ';
        app(Author::class)->titles = ['book'];
        $this->actingAs($this->user('ann'))->get('/author')->assertContent('by ann');

        app(Author::class)->titles = null;
        $this->get('/author')->assertContent('by ann');
        $this->get('/author')->assertContent('by ann');
    }

    public function test_the_test_can_choose_the_guard_a_request_left(): void
    {
        config(['auth.guards.second' => ['driver' => 'session', 'provider' => 'users']]);

        $this->actingAs($this->user('ann'))->actingAs($this->user('bob'), 'second')->get('/second')->assertSee('bob');

        Auth::shouldUse('second');
        $this->get('/whoami')->assertSee('bob');

        $this->actingAsGuest()->get('/whoami')->assertSee('guest');
    }

    public function test_acting_as_follows_the_default_guard_a_request_left(): void
    {
        config(['auth.guards.second' => ['driver' => 'session', 'provider' => 'users']]);

        $this->actingAs($this->user('ann'), Guard::Second)->get('/second')->assertSee('ann');
        $this->actingAs($this->user('bob'))->get('/dashboard')->assertSee('Hello bob');
    }

    public function test_the_token_is_checked_outside_the_testing_environment(): void
    {
        $this->post('/logout')->assertRedirect();

        $this->app['env'] = 'production';
        $this->post('/logout')->assertStatus(419);
    }

    public function test_a_failed_login_flashes_its_error_for_one_request(): void
    {
        $this->from('/login')->post('/login', ['email' => 'ann@example.com', 'password' => 'wrong'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_the_login_limit_counts_across_requests(): void
    {
        // The limiter counts in the cache, which on a real store keeps what the other tests of the run sent.
        Cache::flush();

        foreach (range(1, 3) as $attempt) {
            $this->post('/login', ['email' => 'ann@example.com', 'password' => 'wrong'])->assertRedirect();
        }

        $this->post('/login', ['email' => 'ann@example.com', 'password' => 'wrong'])->assertTooManyRequests();
    }
}
