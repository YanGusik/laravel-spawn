<?php

namespace Spawn\Laravel\Testing;

use Closure;
use Illuminate\Routing\UrlGenerator;
use ReflectionProperty;
use stdClass;
use Traversable;

/**
 * What was written to a service after the container built it, to be written again to another object of the service.
 */
final class ServiceChanges
{
    /** Ends the name under which a snapshot has the items of a collection; an array cast calls no property so. */
    private const ITEMS = "\0\0items";

    /** What an array cast calls the property of a URL generator that holds its default parameters. */
    private const ROUTE_GENERATOR = "\0*\0routeGenerator";

    /**
     * @param  class-string  $class  of the service; an object of another one is not given the changes
     * @param  array<string, mixed>  $values  by property, named as an array cast names it
     * @param  array<string, array<array-key, mixed>>  $lists  by name in a snapshot, the arrays and items of
     *   collections among the values as the test left them, without what a request added since
     */
    private function __construct(
        private readonly string $class,
        private readonly array $values,
        private readonly array $lists = [],
    ) {
    }

    /**
     * The properties of an object, and the items of the collections in them. Any other object in it counts by identity:
     * an auth manager inside changes with every sign-in, and the service has not been written to. Of a URL generator,
     * without what it caches from its request.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(object $service): array
    {
        $state = (array) $service;

        if ($service instanceof UrlGenerator) {
            $state[self::ROUTE_GENERATOR] = $service->getDefaultParameters();
            unset($state["\0*\0request"], $state["\0*\0cachedRoot"], $state["\0*\0cachedScheme"]);

            return $state;
        }

        foreach ($state as $name => $value) {
            if ($value instanceof Traversable || $value instanceof stdClass) {
                $state[$name.self::ITEMS] = (array) $value;
            }
        }

        return $state;
    }

    /**
     * What distinguishes $service from the snapshot $before.
     *
     * @param  self|null  $earlier  changes $service was given after that snapshot; they count at their present value
     * @param  Closure(object): bool  $skip  which objects of a property belong to one request and are not repeated
     */
    public static function since(array $before, object $service, Closure $skip, ?self $earlier = null): self
    {
        $values = [];
        $state = self::snapshot($service);

        foreach ($state as $name => $value) {
            $same = array_key_exists($name, $before) && $before[$name] === $value;

            if ($same && ! array_key_exists($name, $earlier->values ?? [])) {
                continue;
            }

            if (str_ends_with($name, self::ITEMS)) {
                $name = substr($name, 0, -strlen(self::ITEMS));
                $value = ((array) $service)[$name];
            }

            if (! is_object($value) || ! $skip($value)) {
                $values[$name] = $value;
            }
        }

        $lists = array_filter(
            $state,
            static fn (mixed $value, string|int $name): bool => is_array($value)
                && array_key_exists(str_replace(self::ITEMS, '', (string) $name), $values),
            ARRAY_FILTER_USE_BOTH,
        );

        return new self($service::class, $values, $lists);
    }

    /**
     * What is left of these changes after a request that made the snapshot $after of $before, or null when the request
     * wrote over one of them. An array or a collection the request only added to goes on as the request left it.
     *
     * @param  Closure(object): bool  $skip  see since()
     */
    public function outlasting(array $before, array $after, Closure $skip): ?self
    {
        $values = $this->values;

        foreach ($this->lists as $name => $list) {
            if (is_array($before[$name] ?? null)) {
                // Of what the request got: it may write over what an earlier one added.
                $before[$name] = array_intersect_key($list, $before[$name]);
            } elseif (! array_key_exists($name, $before) && array_key_exists($name, $after)) {
                // A readonly list is not repeated, and the request loaded it itself.
                $before[$name] = $list;
            }
        }

        foreach ($values as $name => $_) {
            if (! self::added($before, $after, $name) || ! self::added($before, $after, $name.self::ITEMS)) {
                return null;
            }

            if (is_array($after[$name] ?? null)) {
                $values[$name] = array_filter($after[$name], static fn ($item) => ! is_object($item) || ! $skip($item));
            }
        }

        return new self($this->class, $values, $this->lists);
    }

    /**
     * Whether everything $before has under $name is in $after as well, a level of arrays inside included.
     */
    private static function added(array $before, array $after, string|int $name): bool
    {
        if (! array_key_exists($name, $before) || ! array_key_exists($name, $after)) {
            return array_key_exists($name, $before) === array_key_exists($name, $after);
        }

        if ($before[$name] === $after[$name]) {
            return true;
        }

        if (! is_array($before[$name]) || ! is_array($after[$name])) {
            return false;
        }

        foreach ($before[$name] as $key => $_) {
            if (! self::added($before[$name], $after[$name], $key) || ! array_key_exists($key, $after[$name])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed> by property, named as an array cast names it
     */
    public function values(): array
    {
        return $this->values;
    }

    public function isEmpty(): bool
    {
        return $this->values === [];
    }

    /**
     * These changes, and $later over them.
     */
    public function with(self $later): self
    {
        if ($later->class !== $this->class) {
            return $later;
        }

        return new self($later->class, $later->values + $this->values, $later->lists + $this->lists);
    }

    public function applyTo(object $service): void
    {
        if ($service::class !== $this->class) {
            return;
        }

        foreach ($this->values as $name => $value) {
            if ($service instanceof UrlGenerator && $name === self::ROUTE_GENERATOR) {
                $service->defaults($value);

                continue;
            }

            // "\0Class\0name" for a private property, "\0*\0name" for a protected one.
            $parts = explode("\0", $name);
            $property = end($parts);
            $class = count($parts) === 3 && $parts[1] !== '*' ? $parts[1] : $service;

            if (! property_exists($class, $property)) {
                $service->$property = $value;
            } elseif (! ($reflection = new ReflectionProperty($class, $property))->isReadOnly()) {
                $reflection->setRawValue($service, $value);
            } elseif (is_object($value) && $reflection->isInitialized($service)) {
                // The collection stays the service's own and gets the items.
                (new self($value::class, (array) $value))->applyTo($reflection->getRawValue($service));
            }
        }
    }
}
