<?php

namespace Spawn\Laravel\Foundation;

/**
 * What the container keeps about the objects one coroutine is building: see AsyncApplication::$buildStack.
 */
final class BuildStacks
{
    /** @var array<int, string|int> the classes and factories being built, innermost last */
    public array $classes = [];

    /** @var array<int, array<array-key, mixed>> the parameters each make() was given, innermost last */
    public array $parameters = [];
}
