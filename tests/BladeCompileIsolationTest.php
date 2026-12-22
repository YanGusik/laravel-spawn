<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\ViewServiceProvider;
use Spawn\Laravel\Foundation\AsyncApplication;
use Spawn\Laravel\Tests\Fixtures\SuspendingFilesystem;
use Spawn\Laravel\View\AsyncBladeCompiler;

use function Async\suspend;

/**
 * Templates compiled at once each end up in their own compiled file.
 *
 * The worker has one Blade compiler, and a compile suspends when it reads the source, asks
 * about the compiled file or runs a directive that does I/O. What it keeps on the compiler in
 * the meantime is what another request's compile overwrites, and the result is on disk: every
 * later request gets the wrong page too.
 */
class BladeCompileIsolationTest extends AsyncTestCase
{
    use RendersTemplates;

    /** @pause stands for a directive or precompiler that does I/O while it compiles. */
    private static function pausing(): \Closure
    {
        return static fn (AsyncApplication $app) => $app->make('blade.compiler')->directive('pause', static function (): string {
            suspend();

            return '';
        });
    }

    /**
     * @param  list<string>  $views
     * @return array<string, string>
     */
    private function rendered(AsyncApplication $app, array $views, array $data = []): array
    {
        return $this->runParallel(array_combine($views, array_map(
            static fn (string $view): \Closure => static fn (): string => trim($app->make('view')->make($view, $data)->render()),
            $views,
        )));
    }

    public function test_cold_templates_compiled_at_once_go_into_their_own_files(): void
    {
        $app = $this->rendering(
            ['first' => 'first page', 'second' => 'second page', 'third' => 'third page'],
            files: new SuspendingFilesystem(),
        );

        $expected = ['first' => 'first page', 'second' => 'second page', 'third' => 'third page'];

        $this->assertSame($expected, $this->rendered($app, ['first', 'second', 'third']));
        $this->assertSame($expected, $this->rendered($app, ['first', 'second', 'third']), 'the compiled files are wrong');
    }

    public function test_raw_blocks_and_footers_stay_with_their_template(): void
    {
        $app = $this->rendering([
            'layout' => '[@yield("body")]',
            'first'  => '@extends("layout")@section("body")<i>@verbatim{{ first }}@endverbatim</i>@pause @endsection',
            'second' => '<i>@verbatim{{ second }}@endverbatim</i>@pause',
        ], self::pausing());

        $pages = $this->rendered($app, ['first', 'second']);

        $this->assertSame('[<i>{{ first }}</i> ]', $pages['first']);
        $this->assertSame('<i>{{ second }}</i>', $pages['second']);
    }

    public function test_class_components_open_in_two_templates_close_their_own(): void
    {
        $component = static fn (string $class): string => '@component("'.$class.'", "x", []) @pause @endComponentClass';

        $app = $this->rendering(['first' => '', 'second' => ''], self::pausing());

        $compiled = $this->runParallel([
            'first'  => fn () => $app->make('blade.compiler')->compileString($component('App\First')),
            'second' => fn () => $app->make('blade.compiler')->compileString($component('App\Second')),
        ]);

        foreach (['first' => 'App\First', 'second' => 'App\Second'] as $name => $class) {
            $hash = hash('xxh128', $class);

            $this->assertStringContainsString("\$__componentOriginal{$hash} = \$component;", $compiled[$name]);
            $this->assertStringContainsString("\$component = \$__componentOriginal{$hash};", $compiled[$name]);
        }
    }

    /**
     * A markdown mail holds an echo format of its own for the whole render.
     */
    public function test_an_echo_format_open_in_one_request_does_not_reach_a_page_of_another(): void
    {
        $app = $this->rendering(['page' => '{{ $name }}', 'mail' => '{{ $name }}']);

        $pages = $this->runParallel([
            'mail' => fn () => $app->make('blade.compiler')->usingEchoFormat('strtoupper(%s)', function () use ($app): string {
                suspend();

                $mail = $app->make('view')->make('mail', ['name' => '<b>'])->render();

                suspend();

                return $mail;
            }),
            'page' => fn () => $app->make('view')->make('page', ['name' => '<b>'])->render(),
        ]);

        $this->assertSame(['mail' => '<B>', 'page' => '&lt;b&gt;'], $pages);
        $this->assertSame('&lt;b&gt;', $this->inRequest(fn () => $app->make('view')->make('page', ['name' => '<b>'])->render()));
    }

    public function test_the_echo_format_set_at_boot_is_what_every_request_compiles_with(): void
    {
        $app = $this->rendering(['page' => '{{ $name }}'], static fn () => Blade::withoutDoubleEncoding());

        $this->assertSame(['page' => '&amp;'], $this->rendered($app, ['page'], ['name' => '&amp;']));
    }

    public function test_a_directive_reads_the_path_of_the_template_it_is_in(): void
    {
        $app = $this->rendering(['first' => '@pause @where', 'second' => '@pause @where'], static function (AsyncApplication $app): void {
            self::pausing()($app);

            Blade::directive('where', static fn (): string => basename(Blade::getPath(), '.blade.php'));
        });

        $this->assertSame(['first' => 'first', 'second' => 'second'], $this->rendered($app, ['first', 'second']));
    }

    /**
     * Another package may use Blade in its register(), before this one's provider runs.
     */
    public function test_what_was_registered_on_the_stock_compiler_is_kept(): void
    {
        $early = new class(new AsyncApplication(sys_get_temp_dir())) extends \Illuminate\Support\ServiceProvider {
            public function register(): void
            {
                Blade::directive('hello', static fn (): string => 'hello');
                Blade::bindDirective('path', fn (): string => basename($this->getPath()));
            }
        };

        $app = $this->rendering(['page' => '@hello @path'], providers: [$early::class]);

        $this->assertInstanceOf(AsyncBladeCompiler::class, Blade::getFacadeRoot());
        $this->assertSame(['page' => 'hello page.blade.php'], $this->rendered($app, ['page']));
    }
}
