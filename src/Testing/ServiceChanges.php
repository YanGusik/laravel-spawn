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
    /** What an array cast calls the property of a URL generator that holds its default parameters. */
    private const ROUTE_GENERATOR = "\0*\0routeGenerator";

    /**
     * @param  array<string, mixed>  $values  by property, named as an array cast names it
     */
    private function __construct(private readonly array $values)
    {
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
                $state["$name\0items"] = (array) $value;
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

        foreach (self::snapshot($service) as $name => $value) {
            $same = array_key_exists($name, $before) && $before[$name] === $value;

            if ($same && ! array_key_exists($name, $earlier->values ?? [])) {
                continue;
            }

            if (str_ends_with($name, "\0items")) {
                $name = substr($name, 0, -strlen("\0items"));
                $value = ((array) $service)[$name];
            }

            if (! is_object($value) || ! $skip($value)) {
                $values[$name] = $value;
            }
        }

        return new self($values);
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
        return new self($later->values + $this->values);
    }

    public function applyTo(object $service): void
    {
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
            }
        }
    }
}
