<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Config\Repository;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\NotificationServiceProvider;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Notification as Notifications;
use Illuminate\Translation\TranslationServiceProvider;
use Spawn\Laravel\AsyncServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Foundation\WorkerBootstrap;

use function Async\await;
use function Async\spawn;
use function Async\suspend;

/**
 * `Notification::locale()` decides the language of the notifications of its own send.
 */
class NotificationLocaleIsolationTest extends AsyncTestCase
{
    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);

        parent::tearDown();
    }

    /**
     * A worker with one channel, which sends as a mail relay does, suspending, and records the
     * locale each notifiable was written to in.
     *
     * @param  bool  $early  the channel is registered before this package's provider
     */
    private function worker(\ArrayObject $sent, bool $early = false): AsyncApplication
    {
        $app = new AsyncApplication(sys_get_temp_dir());

        $app->instance('files', new Filesystem());
        $app->instance('path.lang', sys_get_temp_dir());
        $app->instance('config', new Repository([
            'app'   => ['locale' => 'en', 'fallback_locale' => 'en'],
            'async' => ['scoped_services' => [], 'db_pool' => ['enabled' => false]],
        ]));

        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        foreach ([EventServiceProvider::class, TranslationServiceProvider::class,
            \Illuminate\Bus\BusServiceProvider::class, NotificationServiceProvider::class] as $provider) {
            $app->register($provider);
        }

        $extend = static fn () => Notifications::extend('probe', static fn () => new class($sent, $app) {
            public function __construct(private \ArrayObject $sent, private AsyncApplication $app)
            {
            }

            public function send(string $notifiable): void
            {
                $this->sent[$notifiable] = $this->app->getLocale();
                suspend();
            }
        });

        if ($early) {
            $extend();
        }

        $app->register(AsyncServiceProvider::class);

        if (! $early) {
            $extend();
        }

        $app->boot();
        WorkerBootstrap::run($app);

        return $app;
    }

    private static function notification(): Notification
    {
        return new class extends Notification {
            public function via(): array
            {
                return ['probe'];
            }
        };
    }

    public function test_concurrent_sends_each_use_the_locale_they_asked_for(): void
    {
        $sent = new \ArrayObject();
        $this->worker($sent);

        $this->runParallel([
            fn () => Notifications::locale('de')->sendNow(['Anna', 'Bernd'], self::notification()),
            fn () => Notifications::locale('fr')->sendNow(['Chloe', 'Denis'], self::notification()),
            fn () => Notifications::sendNow(['Eve', 'Frank'], self::notification()),
        ]);

        $this->assertEquals(
            ['Anna' => 'de', 'Bernd' => 'de', 'Chloe' => 'fr', 'Denis' => 'fr', 'Eve' => 'en', 'Frank' => 'en'],
            $sent->getArrayCopy(),
        );
    }

    public function test_a_locale_nothing_was_sent_in_ends_with_its_request(): void
    {
        $sent = new \ArrayObject();
        $this->worker($sent);

        $this->inRequest(fn () => Notifications::locale('de'));
        $this->inRequest(fn () => Notifications::sendNow(['Eve'], self::notification()));

        $this->assertSame(['Eve' => 'en'], $sent->getArrayCopy());
    }

    /**
     * Upstream's rule: the locale is for the next send, which a coroutine of the request may make.
     */
    public function test_a_locale_is_used_up_by_one_send_of_the_request(): void
    {
        $sent = new \ArrayObject();
        $this->worker($sent);

        $this->inRequest(function (): void {
            Notifications::locale('de');

            await(spawn(fn () => Notifications::sendNow(['Anna'], self::notification())));
            Notifications::sendNow(['Eve'], self::notification());
        });

        $this->assertSame(['Anna' => 'de', 'Eve' => 'en'], $sent->getArrayCopy());
    }

    public function test_a_channel_registered_before_this_package_is_kept(): void
    {
        $sent = new \ArrayObject();
        $app = $this->worker($sent, early: true);

        $this->inRequest(fn () => Notifications::locale('de')->sendNow(['Anna'], self::notification()));

        $this->assertSame(['Anna' => 'de'], $sent->getArrayCopy());
        $this->assertSame($app->make(ChannelManager::class), Notifications::getFacadeRoot());
    }
}
