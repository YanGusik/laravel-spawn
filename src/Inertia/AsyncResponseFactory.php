<?php

namespace Spawn\Laravel\Inertia;

use Inertia\ResponseFactory;
use Spawn\Laravel\Foundation\RequestContext;

use function Async\root_context;

/**
 * Coroutine-safe Inertia ResponseFactory.
 *
 * The factory is one object per worker, and Inertia keeps the state of a request in its
 * properties: the shared props, the root view, the version, the history and URL settings.
 * They are removed from this object in the constructor, so every read and write Inertia's
 * own methods make falls through to `__get()` and `__set()` and lands in the state of the
 * current request, which starts as a copy of what boot configured. A render that suspends
 * therefore goes on with its own request's state. AsyncViewFactory works the same way.
 *
 * The properties are taken from the installed ResponseFactory, so one that an Inertia
 * upgrade adds is per request as well.
 *
 * Before bootCompleted(), and outside a request, the boot state itself answers.
 */
class AsyncResponseFactory extends ResponseFactory
{
    private const CTX_KEY = 'inertia.state';

    private bool $async = false;

    /** What boot configured: property name => value. */
    private \stdClass $bootState;

    public function __construct()
    {
        $this->bootState = new \stdClass();

        foreach ((new \ReflectionClass(ResponseFactory::class))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $name = $property->getName();
            $this->bootState->$name = $this->$name;

            unset($this->$name);
        }
    }

    public function bootCompleted(): void
    {
        $this->async = true;
    }

    public function getRootView(): string
    {
        return $this->rootView;
    }

    /**
     * @return mixed a reference into the state, so that Inertia's `Arr::set($this->sharedProps, …)`
     *   writes in place
     */
    public function &__get(string $name)
    {
        $state = $this->state();

        return $state->$name;
    }

    public function __set(string $name, mixed $value): void
    {
        $this->state()->$name = $value;
    }

    public function __isset(string $name): bool
    {
        return isset($this->state()->$name);
    }

    public function __unset(string $name): void
    {
        unset($this->state()->$name);
    }

    private function state(): \stdClass
    {
        if (! $this->async) {
            return $this->bootState;
        }

        $context = RequestContext::current();

        if ($context === root_context()) {
            return $this->bootState;
        }

        $state = $context->find(self::CTX_KEY);

        if (! $state instanceof \stdClass) {
            $state = clone $this->bootState;
            $context->set(self::CTX_KEY, $state, replace: true);
        }

        return $state;
    }
}
