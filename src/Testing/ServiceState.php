<?php

namespace Spawn\Laravel\Testing;

use Closure;
use ReflectionObject;
use ReflectionProperty;

/**
 * A per-request service the test made its own, and what the test had made of it when it sent a request.
 *
 * A request gets the object itself, so that the test sees in the variable it holds what the request did; before each
 * request its properties are set back, so that none sees what another did. Objects inside the service are set back by
 * identity alone: one that a request changed stays changed. A service that holds an auth manager, a session or a
 * request cannot be handed over so, and has {@see ServiceChanges}.
 */
final class ServiceState
{
    /** @var list<array{ReflectionProperty, mixed}> */
    private array $values = [];

    /** @var list<ReflectionProperty> properties that had no value yet */
    private array $uninitialized = [];

    public function __construct(public readonly object $service)
    {
        for ($class = new ReflectionObject($service); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                // A parent's own private properties are listed by the parent alone, everything else by the first class.
                if ($property->getDeclaringClass()->getName() !== $class->getName()
                    || $property->isStatic() || $property->isReadOnly() || $property->isVirtual()) {
                    continue;
                }

                if ($property->isInitialized($service)) {
                    $this->values[] = [$property, $property->getRawValue($service)];
                } elseif (! $class->isInternal()) {
                    $this->uninitialized[] = $property;
                }
            }
        }
    }

    /**
     * From now on set the service back to these values.
     *
     * @param  array<string, mixed>  $values  by property, named as an array cast names it
     * @param  bool  $only  whether a property that is not among them has no value, and else keeps the one it had
     */
    public function take(array $values, bool $only): void
    {
        $before = [];

        foreach ($this->values as [$property, $value]) {
            $before[self::nameOf($property)] = $value;
        }

        $properties = [...array_column($this->values, 0), ...$this->uninitialized];
        $values += $only ? [] : $before;
        $this->values = $this->uninitialized = [];

        foreach ($properties as $property) {
            $name = self::nameOf($property);

            if (array_key_exists($name, $values)) {
                $this->values[] = [$property, $values[$name]];
            } else {
                $this->uninitialized[] = $property;
            }
        }
    }

    private static function nameOf(ReflectionProperty $property): string
    {
        $scope = $property->isPrivate() ? "\0{$property->getDeclaringClass()->getName()}\0"
            : ($property->isProtected() ? "\0*\0" : '');

        return $scope.$property->getName();
    }

    /**
     * Set the service back to the state it had when this object was made, and return it.
     */
    public function restore(): object
    {
        foreach ($this->values as [$property, $value]) {
            $property->setRawValue($this->service, $value);
        }

        foreach ($this->uninitialized as $property) {
            if ($property->isInitialized($this->service)) {
                $name = $property->getName();

                Closure::bind(function () use ($name): void {
                    unset($this->$name);
                }, $this->service, $property->getDeclaringClass()->getName())();
            }
        }

        return $this->service;
    }
}
