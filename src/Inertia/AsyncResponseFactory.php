<?php

namespace Spawn\Laravel\Inertia;

use Inertia\Response;
use Inertia\ResponseFactory;
use Inertia\ScrollProp;
use Spawn\Laravel\Foundation\RequestContext;

use function Async\root_context;

/**
 * Coroutine-safe Inertia ResponseFactory.
 *
 * The factory is one object per worker, and Inertia keeps the state of a request in its
 * properties: the shared props, the root view, the version, the history and URL settings.
 * bootCompleted() removes them from this object, so every read and write Inertia's own
 * methods make falls through to `__get()` and `__set()` and lands in the state of the
 * current request, which starts as a copy of what boot configured. A render that suspends
 * therefore goes on with its own request's state. AsyncViewFactory works the same way.
 *
 * The properties are taken from the installed ResponseFactory, so one that an Inertia
 * upgrade adds moves as well, unless it is private.
 *
 * Until bootCompleted() this is the stock factory. After it, code outside any request reads
 * and writes a state of its own, which no request sees.
 */
class AsyncResponseFactory extends ResponseFactory
{
    private const CTX_KEY = 'inertia.state';

    /** What boot configured, property name => value: the template of every other state. */
    private ?\stdClass $bootState = null;

    /**
     * The state of code that runs in the worker's root context. Until bootCompleted() it holds
     * only properties Inertia does not declare, which a macro may keep on the factory.
     */
    private ?\stdClass $outsideState = null;

    /**
     * Take over what the application configured on a stock factory before it was replaced.
     */
    public function adopt(ResponseFactory $stock): static
    {
        foreach (self::movedProperties() as $property) {
            $this->{$property->getName()} = $property->getValue($stock);
        }

        return $this;
    }

    public function bootCompleted(): void
    {
        // A second pass would read the properties back through __get() and lose the template.
        if ($this->bootState !== null) {
            return;
        }

        $state = $this->outsideState ?? new \stdClass();
        $this->outsideState = null;

        foreach (self::movedProperties() as $property) {
            $name = $property->getName();
            $state->$name = $this->$name;

            unset($this->$name);
        }

        $this->bootState = $state;
    }

    public function render($component, $props = []): Response
    {
        // Route::inertia() keeps its props in the route, which every request shares.
        if ($this->bootState !== null && is_array($props)) {
            $props = self::withOwnScrollProps($props);
        }

        return parent::render($component, $props);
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
        if ($this->bootState === null) {
            return $this->outsideState ??= new \stdClass();
        }

        $context = RequestContext::current();

        if ($context === root_context()) {
            return $this->outsideState ??= $this->newState();
        }

        // Inside a request its own context only: a state found above it would be shared.
        $state = RequestContext::inRequest()
            ? $context->findLocal(self::CTX_KEY)
            : $context->find(self::CTX_KEY);

        if (! $state instanceof \stdClass) {
            $state = $this->newState();
            $context->set(self::CTX_KEY, $state, replace: true);
        }

        return $state;
    }

    private function newState(): \stdClass
    {
        $state = clone $this->bootState;
        $state->sharedProps = self::withOwnScrollProps($state->sharedProps);

        return $state;
    }

    /**
     * The props with a copy of every scroll prop among them. It is the one prop of Inertia's
     * that writes to itself while it renders: it keeps the page it resolved, so a shared
     * one would answer every later request with the rows of the first.
     *
     * @param  array<array-key, mixed>  $props
     * @return array<array-key, mixed>
     */
    private static function withOwnScrollProps(array $props): array
    {
        // By value: the tree is copied only along the path to a scroll prop.
        foreach ($props as $key => $value) {
            if ($value instanceof ScrollProp) {
                $props[$key] = clone $value;
            } elseif (is_array($value) && ($own = self::withOwnScrollProps($value)) !== $value) {
                $props[$key] = $own;
            }
        }

        return $props;
    }

    /** @return list<\ReflectionProperty> */
    private static function movedProperties(): array
    {
        return array_values(array_filter(
            (new \ReflectionClass(ResponseFactory::class))->getProperties(),
            static fn (\ReflectionProperty $property): bool => ! $property->isStatic() && ! $property->isPrivate(),
        ));
    }
}
