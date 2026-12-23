<?php

namespace Spawn\Laravel\Tests;

use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use Throwable;

/**
 * Outside a request, in artisan, a queue worker or a test between its requests, the database manager and the services
 * on it answer as Laravel's own do.
 */
class OutsideRequestConnectionTest extends AsyncTestCase
{
    use BootsTenantWorker;

    /** @return array<string, array{Closure(DatabaseManager, Application, Closure): mixed}> */
    public static function uses(): array
    {
        $who = fn (DatabaseManager $db, string $name) => $db->connection($name)->table('who')->value('name');

        return [
            'config() and purge()' => [function ($db, $app, $settings) use ($who) {
                $names = [$who($db, 'tenant')];
                $app['config']->set('database.connections.tenant.database', $settings('a')['database']);
                $names[] = $who($db, 'tenant');
                $db->purge('tenant');

                return [...$names, $who($db, 'tenant')];
            }],
            'an object taken before the switch' => [function ($db, $app, $settings) use ($who) {
                $connection = $db->connection('tenant');
                $app['config']->set('database.connections.tenant.database', $settings('a')['database']);
                $db->purge('tenant');

                return $connection->table('who')->value('name');
            }],
            'connectUsing() twice' => [function ($db, $app, $settings) {
                $db->connectUsing('t', $settings('a'));
                $db->connectUsing('t', $settings('b'));
            }],
            'connectUsing() by force' => [function ($db, $app, $settings) use ($who) {
                $db->connectUsing('t', $settings('a'));
                $db->connectUsing('t', $settings('b'), true);

                return [$who($db, 't'), array_keys($db->getConnections())];
            }],
            'connectUsing() and purge()' => [function ($db, $app, $settings) {
                $db->connectUsing('t', $settings('a'));
                $db->purge('t');
                $db->connection('t');
            }],
            'connectUsing() and a lost link' => [function ($db, $app, $settings) {
                $db->connectUsing('t', $settings('a'))->disconnect();
                $db->connection('t')->select('select 1');
            }],
            'connectUsing() for a name in use' => [function ($db, $app, $settings) {
                $db->connection('tenant');
                $db->connectUsing('tenant', $settings('a'));
            }],
            'build() and purge()' => [function ($db, $app, $settings) use ($who) {
                $names = [$db->build(['name' => 't'] + $settings('a'))->table('who')->value('name')];
                $db->purge('t');

                return [...$names, $who($db, 't')];
            }],
            'extend() and forgetExtension()' => [function ($db, $app, $settings) use ($who) {
                $db->extend('tenant', fn ($config, $name) => $app->make('db.factory')->make($settings('a'), $name));
                $names = [$who($db, 'tenant')];
                $db->forgetExtension('tenant');
                $names[] = $who($db, 'tenant');
                $db->purge('tenant');

                return [...$names, $who($db, 'tenant')];
            }],
            'an unknown name' => [fn ($db) => $db->connection('nobody')],
        ];
    }

    #[DataProvider('uses')]
    public function test_the_manager_answers_as_laravels(Closure $use): void
    {
        $laravel = new Application(sys_get_temp_dir());
        $laravel->instance('config', new \Illuminate\Config\Repository(
            ['database' => ['default' => 'tenant', 'connections' => ['tenant' => $this->settings('central')]]],
        ));
        $laravel->register(\Illuminate\Events\EventServiceProvider::class);
        $laravel->register(\Illuminate\Database\DatabaseServiceProvider::class);
        $laravel->boot();
        $expected = $this->outcome($use, $laravel->make('db'), $laravel);

        $this->startWorker(serve: false);
        $this->assertSame($expected, $this->outcome($use, $this->db, $this->app), 'in artisan');
    }

    private function outcome(Closure $use, DatabaseManager $db, Application $app): mixed
    {
        try {
            return $use($db, $app, $this->settings(...));
        } catch (Throwable $e) {
            return $e::class.': '.$e->getMessage();
        }
    }

    /** A test between its requests registers as the worker: the requests it sends find the connection. */
    public function test_what_a_test_registers_between_its_requests_is_there_for_them(): void
    {
        $this->startWorker();
        $this->app->betweenRequests(true);

        $this->db->connectUsing('t', $this->settings('a'));
        $this->db->extend('tenant', fn (array $config, string $name) => $this->app->make('db.factory')
            ->make(['database' => $this->file('b')] + $config, $name));
        $this->db->purge('tenant');

        $this->app->betweenRequests(false);
        $this->assertSame([['a', 'b'], ['a', 'b']], [
            $this->request(fn () => [$this->who('t'), $this->who()]),
            $this->request(fn () => [$this->who('t'), $this->who()]),
        ]);

        $this->app->betweenRequests(true);
        $this->db->purge('t');
        $this->assertSame(['tenant'], array_keys($this->db->getConnections()));
    }
}
