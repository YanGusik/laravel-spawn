<?php

namespace Spawn\Laravel\Testing;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\UrlGenerator;
use ReflectionObject;
use ReflectionProperty;

/**
 * A per-request service the test made its own, and what the test had made of it when it sent a request.
 *
 * A request gets the object itself, so that the test sees in the variable it holds what the request did; before each
 * request its properties are set back, so that none sees what another did. Objects inside the service are set back by
 * identity alone: one that a request changed stays changed. A service with a per-request service of the test inside
 * goes to the request as a copy, see {@see TestWorker}.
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
     * Set the service back to the state it had when this object was made, and return it. A URL generator is put on
     * $request.
     */
    public function restore(Request $request): object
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

        if ($this->service instanceof UrlGenerator) {
            $this->service->setRequest($request);
        }

        return $this->service;
    }
}
