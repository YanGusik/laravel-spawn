<?php

namespace Spawn\Laravel\Tests\SampleApp\Suite\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use PHPUnit\Framework\Attributes\Group;
use Spawn\Laravel\Tests\SampleApp\App\Author;
use Spawn\Laravel\Tests\SampleApp\App\Tenant;
use Spawn\Laravel\Tests\SampleApp\App\User;
use Spawn\Laravel\Tests\SampleApp\Suite\TestCase;

/** What differs from the ordinary mode: these fail there. */
#[Group('worker')]
class WorkerModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_requests_run_in_an_application_in_async_mode(): void
    {
        $this->assertTrue($this->app->isAsyncModeEnabled());
        $this->get('/console')->assertSee('false');
        $this->assertTrue($this->app->runningInConsole());
    }

    public function test_the_language_of_dates_a_request_chose_ends_with_it(): void
    {
        $this->get('/settings/change');

        $this->get('/month')->assertSee('March');
    }

    public function test_configuration_and_locale_written_by_a_request_end_with_it(): void
    {
        $this->get('/settings/change')->assertSee('left by a request');
        $this->assertSame('fr', app()->getLocale());

        $this->getJson('/settings')->assertJson(['debug_note' => null, 'locale' => 'en']);

        $this->get('/settings/change');
        config(['app.name' => 'Second']);

        $this->getJson('/settings')->assertExactJson(['name' => 'Second', 'debug_note' => null, 'locale' => 'en']);
    }

    public function test_a_per_request_service_written_by_a_request_ends_with_it(): void
    {
        $this->get('/tenant/acme')->assertSee('acme');

        $this->get('/tenant')->assertSee('none');
    }

    public function test_a_user_signed_in_without_a_session_ends_with_the_request(): void
    {
        $ann = $this->user('ann');

        $this->get("/once/$ann->id")->assertSee('ann');
        $this->assertAuthenticatedAs($ann);

        $this->get('/whoami')->assertSee('guest');
    }

    public function test_a_service_the_test_holds_is_set_back_before_each_request(): void
    {
        $tenant = app(Tenant::class);
        $tenant->name = 'by test';
        $tenant->notes->push('first');

        $this->post('/tenant/note/second')->assertSee('first,second');
        $this->get('/tenant')->assertSee('by test');
    }

    public function test_what_the_test_wrote_ends_with_a_request_that_writes_over_it(): void
    {
        $tenant = app(Tenant::class);
        $tenant->name = 'by test';
        app(Author::class)->prefix = 'by ';

        $this->get('/tenant/acme');
        $this->assertSame('acme', $tenant->name);
        $this->get('/author/prefix/from');
        $this->assertSame('from ', app(Author::class)->prefix);

        $this->get('/tenant')->assertContent('none');
        $this->get('/author')->assertContent('nobody');
    }

    public function test_a_query_of_a_spawned_coroutine_is_refused_while_the_test_holds_a_transaction(): void
    {
        $this->withoutExceptionHandling();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Use DatabaseTruncation');

        $this->get('/spawn/orders');
    }

    public function test_a_coroutine_left_by_a_request_ends_in_the_context_of_that_request(): void
    {
        $this->actingAs(new User(['name' => 'ann']))->get('/spawn/audit')->assertSee('accepted');
        $this->actingAs(new User(['name' => 'bob']));

        $this->assertSame('ann', Cache::get('audit'));
    }

    public function test_a_scoped_class_or_interface_is_one_object_in_a_request(): void
    {
        $this->get('/visitor')->assertContent('same');
        $this->get('/locator')->assertContent('same');
    }

    public function test_what_each_request_adds_beside_it_leaves_what_the_test_wrote(): void
    {
        Context::add('tenant', 'acme');

        $this->get('/traced/1')->assertContent('acme');
        $this->get('/traced/2')->assertContent('acme');
        $this->get('/traced/3')->assertContent('acme');
    }

    public function test_a_service_a_request_replaced_can_be_changed_again(): void
    {
        app(Tenant::class)->name = 'by test';
        $this->get('/tenant-replaced');

        app(Tenant::class)->name = 'by test again';
        $this->get('/tenant')->assertContent('by test again');
        $this->get('/tenant/acme')->assertContent('acme');
    }
}
