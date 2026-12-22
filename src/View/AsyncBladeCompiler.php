<?php

namespace Spawn\Laravel\View;

use Illuminate\View\Compilers\BladeCompiler;

use function Async\coroutine_context;

/**
 * A Blade compiler whose compile state belongs to the coroutine that compiles.
 *
 * There is one compiler per worker, and what a provider registers on it (directives,
 * conditions, component aliases, precompilers) is the worker's. A compile, though, keeps the
 * template it works on in properties, and it suspends: it reads the source, asks whether the
 * compiled file exists and writes it. Shared, two cold templates compiled at once end with one
 * written into the other's compiled file, and the page stays wrong until the file is removed.
 *
 * The state moves the way {@see AsyncViewFactory} moves the render state: the properties are
 * removed from this object, so the framework's own methods read and write them through
 * `__get()` and `__set()`, in a {@see BladeCompileState}. It belongs to the coroutine and not
 * to the request, because two coroutines of one request compile and send mail side by side. A
 * coroutine inherits none of it: `setEchoFormat()` called in a request holds in the coroutine
 * that called it.
 *
 * What outlives a coroutine is the echo format set before bootCompleted(): it is the worker's,
 * and every coroutine starts with it.
 */
class AsyncBladeCompiler extends BladeCompiler
{
    /**
     * The properties of BladeCompiler and its concerns that one compile writes.
     *
     * Checked against the framework by BladeCompileStateTest, which fails when an upgrade
     * adds a property that is in neither this list nor its list of configuration.
     */
    private const COMPILE_STATE = [
        'path',
        'footer',
        'rawBlocks',
        'echoFormat',
        'forElseCounter',
        'lastFragment',
        'lastSection',
        'firstCaseInSwitch',
    ];

    /** The hashes of the class components a compile has open; a static property upstream. */
    private const COMPONENT_HASHES = 'blade.component-hashes';

    private bool $async = false;

    private string $bootEchoFormat = self::DEFAULT_ECHO_FORMAT;

    /**
     * @param  BladeCompiler  $stock  the compiler the framework built, with whatever providers have
     *   registered on it so far
     */
    public function __construct(BladeCompiler $stock)
    {
        foreach (self::COMPILE_STATE as $property) {
            unset($this->$property);
        }

        foreach (array_diff_key(get_object_vars($stock), array_flip(self::COMPILE_STATE)) as $property => $value) {
            $this->$property = $value;
        }

        $this->bootEchoFormat = $stock->echoFormat;

        // Blade::bindDirective() bound its handler to the compiler it was called on.
        foreach ($this->customDirectives as $name => $handler) {
            if ($handler instanceof \Closure && (new \ReflectionFunction($handler))->getClosureThis() === $stock) {
                $this->customDirectives[$name] = $handler->bindTo($this, BladeCompiler::class);
            }
        }
    }

    public function bootCompleted(): void
    {
        $this->async = true;
    }

    public function setEchoFormat($format)
    {
        if (! $this->async) {
            $this->bootEchoFormat = $format;
        }

        parent::setEchoFormat($format);
    }

    /**
     * @return mixed a reference into this coroutine's compile state, so that the inherited
     *   methods can modify its arrays and counters in place
     */
    public function &__get(string $name)
    {
        $state = $this->compileState();

        return $state->$name;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->compileState()->$name = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->compileState()->$name);
    }

    public function __unset(string $name): void
    {
        unset($this->compileState()->$name);
    }

    /*
     * The two methods below move the static stack of component hashes. A static property has no
     * magic access, so the value passes through the framework's own stack for the length of one
     * call, in which nothing can suspend.
     */

    public static function newComponentHash(string $component)
    {
        $hash = parent::newComponentHash($component);

        $hashes = self::componentHashes();
        $hashes[] = array_pop(static::$componentHashStack);

        coroutine_context()->set(self::COMPONENT_HASHES, $hashes, replace: true);

        return $hash;
    }

    public function compileEndComponentClass()
    {
        $hashes = self::componentHashes();
        static::$componentHashStack[] = array_pop($hashes);

        coroutine_context()->set(self::COMPONENT_HASHES, $hashes, replace: true);

        return parent::compileEndComponentClass();
    }

    /**
     * @return list<string>
     */
    private static function componentHashes(): array
    {
        return coroutine_context()->findLocal(self::COMPONENT_HASHES) ?? [];
    }

    private function compileState(): BladeCompileState
    {
        $context = coroutine_context();
        $state   = $context->findLocal($this);

        if ($state === null) {
            $state = new BladeCompileState();
            $state->echoFormat = $this->bootEchoFormat;

            $context->set($this, $state);
        }

        return $state;
    }
}
