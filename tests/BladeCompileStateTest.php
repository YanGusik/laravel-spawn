<?php

namespace Spawn\Laravel\Tests;

use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use Spawn\Laravel\View\AsyncBladeCompiler;
use Spawn\Laravel\View\BladeCompileState;

/**
 * The list of properties AsyncBladeCompiler moves per coroutine, checked against the framework
 * it was written for.
 *
 * A property added by a Laravel upgrade stays shared by the worker until it is classified, and
 * nothing about that fails on its own. This test is what makes the upgrade say so.
 */
class BladeCompileStateTest extends TestCase
{
    /**
     * Properties that describe the worker rather than a compile.
     */
    private const CONFIGURATION = [
        'files', 'cachePath', 'basePath', 'shouldCache', 'compiledExtension', 'shouldCheckTimestamps',
        'extensions', 'customDirectives', 'conditions', 'prepareStringsForCompilationUsing', 'precompilers',
        'compilers', 'rawTags', 'contentTags', 'escapedTags', 'anonymousComponentPaths',
        'anonymousComponentNamespaces', 'classComponentAliases', 'classComponentNamespaces',
        'compilesComponentTags', 'echoHandlers', 'encodingOptions',
    ];

    /** AsyncBladeCompiler overrides the methods that use it. */
    private const STATIC_STATE = ['componentHashStack'];

    /**
     * @return string[]
     */
    private function compileState(): array
    {
        return (new ReflectionClassConstant(AsyncBladeCompiler::class, 'COMPILE_STATE'))->getValue();
    }

    public function test_every_property_of_the_framework_compiler_is_classified(): void
    {
        $declared = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new ReflectionClass(BladeCompiler::class))->getProperties(),
        );

        $this->assertSame(
            [],
            array_values(array_diff($declared, $this->compileState(), self::CONFIGURATION, self::STATIC_STATE)),
            'Illuminate\View\Compilers\BladeCompiler grew a property. Add it to AsyncBladeCompiler::COMPILE_STATE '
            .'and BladeCompileState if a compile writes it, or to this test\'s CONFIGURATION if the worker owns it.',
        );
    }

    public function test_the_state_holder_carries_the_moved_properties_at_the_frameworks_defaults(): void
    {
        $defaults = (new ReflectionClass(BladeCompiler::class))->getDefaultProperties();
        $expected = [];

        foreach ($this->compileState() as $name) {
            $expected[$name] = $defaults[$name];
        }

        $this->assertSame($expected, get_object_vars(new BladeCompileState()));
    }
}
