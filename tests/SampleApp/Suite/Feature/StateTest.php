<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Spawn\Laravel\Tests\SampleApp\App\Tenant;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

use function Illuminate\Support\defer;

class StateTest extends TestCase
{
    public function test_session_data_reaches_the_request_and_comes_back(): void
    {
        $this->withSession(['visits' => 4])->get('/visits')->assertSee('5')->assertSessionHas('visits', 5);
        $this->get('/visits')->assertSee('6');

        $this->flushSession();
        $this->get('/visits')->assertSee('1');
    }

    public function test_configuration_and_locale_written_by_the_test_reach_every_request(): void
    {
        config(['app.name' => 'Under test']);
        app()->setLocale('de');

        $this->getJson('/settings')->assertExactJson(['name' => 'Under test', 'debug_note' => null, 'locale' => 'de']);
        $this->getJson('/settings')->assertJson(['name' => 'Under test', 'locale' => 'de']);
    }

    public function test_the_language_of_dates_follows_the_locale_the_test_set(): void
    {
        app()->setLocale('de');
        $this->get('/month')->assertSee('März');
        $this->get('/settings/change');

        app()->setLocale('fr');
        $this->get('/month')->assertSee('mars');
        $this->get('/month')->assertSee('mars');
    }

    public function test_configuration_written_between_requests_reaches_the_next_one(): void
    {
        $this->get('/settings/change')->assertSee('left by a request');

        config(['app.name' => 'Second']);

        $this->getJson('/settings')->assertJson(['name' => 'Second']);
    }

    public function test_a_per_request_service_the_test_changed_reaches_every_request(): void
    {
        app(Tenant::class)->name = 'acme';

        $this->get('/tenant')->assertSee('acme');
        $this->get('/tenant')->assertSee('acme');
    }

    public function test_the_test_sees_in_the_service_it_holds_what_the_request_did(): void
    {
        $tenant = app(Tenant::class);

        $this->get('/tenant/acme');

        $this->assertSame('acme', $tenant->name);
        $this->assertSame($tenant, app(Tenant::class));
    }

    public function test_a_change_inside_a_service_between_requests_reaches_the_next_one(): void
    {
        $this->post('/tenant/note/one')->assertSee('one');

        app(Tenant::class)->notes->push('two');

        $this->post('/tenant/note/three')->assertSee('two,three');
    }

    public function test_url_defaults_and_root_set_by_the_test_reach_every_request(): void
    {
        URL::forceRootUrl('http://shop.test');
        URL::defaults(['name' => 'acme']);

        $this->get('/link')->assertSee('http://shop.test/tenant/acme');
        $this->get('/link')->assertSee('http://shop.test/tenant/acme');
    }

    public function test_a_cached_value_outlives_the_request_that_stored_it(): void
    {
        $answer = $this->get('/cached')->getContent();

        $this->assertSame($answer, Cache::get('answer'));
        $this->get('/cached')->assertSee($answer);
    }

    public function test_time_travel_reaches_the_request(): void
    {
        $this->travelTo('2030-05-06');

        $this->get('/now')->assertSee('2030-05-06');
    }

    public function test_redirects_are_followed(): void
    {
        $this->followingRedirects()->get('/dashboard')->assertOk()->assertSee('login form');
    }

    public function test_a_setting_equal_to_what_a_request_left_is_the_test_s(): void
    {
        $this->get('/settings/change');
        config(['app.note' => 'left by a request']);
        app()->setLocale('fr');

        $this->getJson('/settings')->assertJson(['debug_note' => 'left by a request', 'locale' => 'fr']);
    }

    public function test_what_the_test_deferred_runs_once(): void
    {
        $runs = 0;
        defer(function () use (&$runs): void {
            $runs++;
        });

        $this->get('/whoami');
        $this->get('/whoami');

        $this->assertSame(1, $runs);
    }

    public function test_the_root_url_forced_after_a_request_reaches_named_routes(): void
    {
        $this->from('/login')->post('/login');
        URL::forceRootUrl('http://shop.test');

        $this->assertSame('http://shop.test/login', route('login'));
    }
}
