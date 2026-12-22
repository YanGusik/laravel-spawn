<?php

namespace Spawn\Laravel\View;

use Illuminate\View\Compilers\BladeCompiler;

/**
 * What one coroutine's compile of a Blade template writes on the compiler.
 *
 * The defaults match the framework's, because {@see AsyncBladeCompiler} hands this object to
 * unmodified framework code that expects them. Every property here is also named in
 * `AsyncBladeCompiler::COMPILE_STATE`, which is what takes it off the compiler;
 * `BladeCompileStateTest` fails when the two lists diverge.
 */
final class BladeCompileState
{
    /**
     * The template being compiled. The compiled file is named after it once the source has been
     * read, so a path another coroutine wrote in between puts this template in that one's file.
     */
    public ?string $path = null;

    public array $footer = [];

    public array $rawBlocks = [];

    /**
     * The one property that outlives a compile: `usingEchoFormat()` holds it for the whole
     * render of a markdown mail, and it names the compiled file as well as its escaping.
     */
    public string $echoFormat = BladeCompiler::DEFAULT_ECHO_FORMAT;

    public int $forElseCounter = 0;

    public ?string $lastFragment = null;

    public ?string $lastSection = null;

    public bool $firstCaseInSwitch = true;
}
