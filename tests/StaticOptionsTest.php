<?php

namespace Spawn\Laravel\Tests;

use PHPUnit\Framework\TestCase;
use Spawn\Laravel\Server\TrueAsyncServer;
use TrueAsync\StaticHandler;

/**
 * A static mount option naming a policy the server does not have fails the start with its
 * name, instead of serving with the default. The options that do apply are checked end to
 * end in RequestConversionE2ETest.
 */
class StaticOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        if (!class_exists(StaticHandler::class)) {
            $this->markTestSkipped('The true_async_server extension is not loaded.');
        }
    }

    public function test_an_unknown_dotfile_policy_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'dotfiles' must be one of deny, allow, ignore, got 'open'");

        $this->apply(['dotfiles' => 'open']);
    }

    public function test_a_framing_header_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'headers' must not set Content-Length");

        $this->apply(['headers' => ['Content-Length' => '100']]);
    }

    public function test_headers_written_as_a_list_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("'headers' must map names to values");

        $this->apply(['headers' => ['X-A: b']]);
    }

    public function test_an_enum_case_is_taken_as_it_is(): void
    {
        $this->apply(['dotfiles' => \TrueAsync\StaticDotfiles::ALLOW, 'index' => null]);

        $this->addToAssertionCount(1);
    }

    public function test_a_policy_is_read_in_any_case(): void
    {
        $this->apply(['dotfiles' => 'ALLOW', 'symlinks' => 'Owner_Match']);

        $this->addToAssertionCount(1);
    }

    private function apply(array $options): void
    {
        $apply = new \ReflectionMethod(TrueAsyncServer::class, 'applyStaticOptions');
        $apply->invoke(new TrueAsyncServer('', ''), new StaticHandler('/', sys_get_temp_dir()), $options);
    }
}
