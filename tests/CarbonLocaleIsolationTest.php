<?php

namespace Spawn\Laravel\Tests;

use Carbon\Carbon;
use Carbon\CarbonInterval;
use Carbon\FactoryImmutable;
use Carbon\Translator;
use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\TranslationServiceProvider;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;

use function Async\await;
use function Async\spawn;
use function Async\suspend;

/**
 * `App::setLocale()` changes the language of Carbon's dates for the request that called it.
 *
 * Carbon's own service provider, which every Laravel application has, passes the locale on to
 * Carbon, and Carbon keeps it for the whole process.
 */
class CarbonLocaleIsolationTest extends AsyncTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FactoryImmutable::getDefaultInstance()->setTranslator(new Translator('en'));
    }

    protected function tearDown(): void
    {
        FactoryImmutable::getDefaultInstance()->setTranslator(new Translator('en'));
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    private function worker(string $locale = 'en', ?callable $boot = null): AsyncApplication
    {
        $app = new AsyncApplication(sys_get_temp_dir());

        $app->instance('files', new Filesystem());
        $app->instance('path.lang', sys_get_temp_dir());
        $app->instance('config', new Repository([
            'app'   => ['locale' => $locale, 'fallback_locale' => 'en'],
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
        ]));

        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        $app->register(EventServiceProvider::class);
        $app->register(TranslationServiceProvider::class);
        $app->register(\Carbon\Laravel\ServiceProvider::class);
        $app->register(AsyncServiceProvider::class);
        $app->boot();

        if ($boot !== null) {
            $boot();
        }

        WorkerBootstrap::run($app);

        return $app;
    }

    private static function march(): string
    {
        return Carbon::create(2026, 3, 1)->translatedFormat('F');
    }

    public function test_the_locale_of_a_request_does_not_reach_a_later_one(): void
    {
        $app = $this->worker();

        $this->assertSame('März', $this->inRequest(function () use ($app): string {
            $app->setLocale('de');

            return self::march();
        }));
        $this->assertSame('March', $this->inRequest(self::march(...)));
    }

    public function test_overlapping_requests_each_get_dates_in_their_own_language(): void
    {
        $app = $this->worker();

        $in = static fn (string $locale): \Closure => static function () use ($app, $locale): array {
            $app->setLocale($locale);
            suspend();

            return [
                self::march(),
                Carbon::now()->subDays(3)->diffForHumans(),
                CarbonInterval::hours(2)->forHumans(),
                Carbon::getLocale(),
            ];
        };

        $this->assertSame([
            'de' => ['März', 'vor 3 Tagen', '2 Stunden', 'de'],
            'fr' => ['mars', 'il y a 3 jours', '2 heures', 'fr'],
            'en' => 'March',
        ], $this->runParallel([
            'de' => $in('de'),
            'fr' => $in('fr'),
            'en' => function (): string {
                suspend();

                return self::march();
            },
        ]));
    }

    public function test_a_coroutine_of_the_request_has_its_language(): void
    {
        $app = $this->worker();

        $this->assertSame('März', $this->inRequest(function () use ($app): string {
            $app->setLocale('de');

            return await(spawn(self::march(...)));
        }));
    }

    public function test_a_request_that_sets_no_locale_gets_the_one_of_boot(): void
    {
        $app = $this->worker('fr');

        $this->assertSame('mars', $this->inRequest(self::march(...)));
        $this->assertSame('March', $this->inRequest(function () use ($app): string {
            $app->setLocale('en');

            return self::march();
        }));
        $this->assertSame('mars', $this->inRequest(self::march(...)));
    }

    /**
     * Carbon spells a locale its own way, and keeps the one it has when it does not know the
     * one asked for.
     */
    public function test_a_locale_is_resolved_as_carbon_resolves_it(): void
    {
        $this->worker();

        $this->assertSame(['pt_BR', 'pt_BR', 'de', 'de'], $this->inRequest(static function (): array {
            $seen = [];

            foreach (['pt-br', 'pt-br', 'de', 'xx'] as $locale) {
                Carbon::setLocale($locale);
                $seen[] = Carbon::getLocale();
            }

            return $seen;
        }));
        $this->assertSame('en', $this->inRequest(Carbon::getLocale(...)));
    }

    public function test_messages_the_application_changed_at_boot_are_kept(): void
    {
        $this->worker(boot: static fn () => Carbon::getTranslator()->setMessages('en', ['day' => ':count sleep|:count sleeps']));

        $this->assertSame('3 sleeps', $this->inRequest(static fn (): string => CarbonInterval::days(3)->forHumans()));
    }
}
