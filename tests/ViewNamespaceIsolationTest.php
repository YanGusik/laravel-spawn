<?php

namespace Spawn\Laravel\Tests;

use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\View;
use Spawn\Laravel\Foundation\AsyncApplication;

use function Async\await;
use function Async\spawn;
use function Async\suspend;

/**
 * A view namespace one render points elsewhere stays where it was for everyone else.
 *
 * Rendering a markdown mail points `mail` at the HTML components, renders, points it at the
 * text ones and renders again, on the one finder of the worker. A template that suspends in
 * between, on a lazy relation for one, leaves the namespace to whichever mail set it last.
 */
class ViewNamespaceIsolationTest extends AsyncTestCase
{
    use RendersTemplates;

    /** The html and text components, and a mail that suspends before it opens one. */
    private const MAIL = [
        'components.html.box' => '<b>{{ $slot }}</b>',
        'components.text.box' => '* {{ $slot }}',
        'mail' => "<?php \\Async\\suspend(); ?>@component('mail::box')<?php \\Async\\suspend(); ?>{{ \$name }}@endcomponent",
        'page' => '<p>{{ $name }}</p>',
    ];

    private function mailing(): AsyncApplication
    {
        $app = $this->rendering(self::MAIL);

        mkdir($this->views.'/components/html/themes');
        file_put_contents($this->views.'/components/html/themes/default.css', 'b { color: red; }');

        $app->instance(Markdown::class, new Markdown($app->make('view'), ['paths' => [$this->views.'/components']]));

        return $app;
    }

    /**
     * @return array{html: string, text: string}
     */
    private function mail(AsyncApplication $app, string $name): array
    {
        $markdown = $app->make(Markdown::class);

        return [
            'html' => (string) $markdown->render('mail', ['name' => $name]),
            'text' => (string) $markdown->renderText('mail', ['name' => $name]),
        ];
    }

    private function assertMail(string $name, array $mail): void
    {
        $this->assertStringContainsString('<b style="color: red;">'.$name.'</b>', $mail['html']);
        $this->assertSame('* '.$name, trim($mail['text']));
    }

    public function test_markdown_mails_sent_by_concurrent_requests_keep_their_components(): void
    {
        $app = $this->mailing();

        $mails = $this->runParallel([
            'Ann'  => fn () => $this->mail($app, 'Ann'),
            'Bob'  => function () use ($app): array {
                suspend();

                return $this->mail($app, 'Bob');
            },
            'text' => fn () => trim((string) $app->make(Markdown::class)->renderText('mail', ['name' => 'Eve'])),
        ]);

        $this->assertMail('Ann', $mails['Ann']);
        $this->assertMail('Bob', $mails['Bob']);
        $this->assertSame('* Eve', $mails['text']);
    }

    public function test_markdown_mails_one_request_sends_side_by_side_keep_their_components(): void
    {
        $app = $this->mailing();

        [$html, $text] = $this->inRequest(function () use ($app): array {
            $html = spawn(fn () => (string) $app->make(Markdown::class)->render('mail', ['name' => 'Ann']));
            $text = spawn(fn () => (string) $app->make(Markdown::class)->renderText('mail', ['name' => 'Bob']));

            return [await($html), await($text)];
        });

        $this->assertStringContainsString('<b style="color: red;">Ann</b>', $html);
        $this->assertSame('* Bob', trim($text));
    }

    /**
     * The mail compiles with an echo format of its own, which it holds while it is suspended.
     */
    public function test_a_page_rendered_beside_a_markdown_mail_is_escaped_as_a_page(): void
    {
        $app = $this->mailing();

        $rendered = $this->runParallel([
            'mail' => fn () => $this->mail($app, 'Ann'),
            'page' => fn () => $app->make('view')->make('page', ['name' => '<i>'])->render(),
        ]);

        $this->assertMail('Ann', $rendered['mail']);
        $this->assertSame('<p>&lt;i&gt;</p>', $rendered['page']);

        $compiled = implode('', array_map(file_get_contents(...), glob($this->views.'/compiled/*.php')));

        $this->assertSame(1, substr_count($compiled, '<p>'), 'the page was compiled in the mail\'s echo format too');
    }

    /**
     * A middleware that picks a theme sets it for the whole request.
     */
    public function test_a_namespace_replaced_in_a_request_holds_in_its_coroutines_and_nowhere_else(): void
    {
        $app = $this->rendering(
            ['base.box' => 'base', 'dark.box' => 'dark', 'light.box' => 'light'],
            fn () => View::addNamespace('theme', $this->views.'/base'),
        );

        $boxIn = fn (string $theme): \Closure => function () use ($theme): string {
            View::replaceNamespace('theme', $this->views.'/'.$theme);
            suspend();

            return await(spawn(fn () => View::make('theme::box')->render()));
        };

        $this->assertSame(
            ['dark' => 'dark', 'light' => 'light', 'base' => 'base'],
            $this->runParallel([
                'dark'  => $boxIn('dark'),
                'light' => $boxIn('light'),
                'base'  => fn () => View::make('theme::box')->render(),
            ]),
        );
        $this->assertSame('base', $this->inRequest(fn () => View::make('theme::box')->render()));
    }

    /**
     * Blade registers the namespace of its inline components on the first request that renders
     * one, and keeps the view names it found for every request after it.
     */
    public function test_a_namespace_added_in_a_request_is_the_workers(): void
    {
        $app = $this->rendering(['late.box' => 'late']);

        $this->inRequest(fn () => $app->make('view')->addNamespace('late', $this->views.'/late'));

        $this->assertSame('late', $this->inRequest(fn () => $app->make('view')->make('late::box')->render()));
    }
}
