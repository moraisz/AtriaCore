<?php

declare(strict_types=1);

namespace Atria\System;

use Atria\System\Contracts\Resettable;
use ReflectionClass;
use ReflectionException;
use Exception;

/**
 * Dependency injection container. Creates services from what was registered and, for a class
 * that was not, from the types of its constructor parameters.
 *
 * In worker mode the container outlives the request, and so do its singletons.
 */
final class Container
{
    /**
     * @var array<string, mixed> Bindings of interfaces to implementations
     */
    private array $bindings = [];

    /**
     * @var array<string, bool> Singleton flags
     */
    private array $singletons = [];

    /**
     * @var array<string, object> Singleton instances
     */
    private array $instances = [];

    /** @var array<string, bool> Request-scoped flags */
    private array $scoped = [];

    /** @var array<string, object> Request-scoped instances */
    private array $scopedInstances = [];

    /**
     * Registers a service that is created again every time it is resolved.
     *
     * @param callable|string|null $concrete A class name, a factory that receives the container,
     *                                       or null to create $abstract itself.
     */
    public function bind(string $abstract, callable|string|null $concrete = null): void
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }

        $this->bindings[$abstract] = $concrete;
        $this->singletons[$abstract] = false;
        unset($this->scoped[$abstract], $this->instances[$abstract], $this->scopedInstances[$abstract]);
    }

    /**
     * Registers a service that is created once and shared. In worker mode it is kept across
     * requests, so it must not hold state of a request unless it implements Resettable.
     *
     * @param callable|string|null $concrete A class name, a factory that receives the container,
     *                                       or null to create $abstract itself.
     */
    public function singleton(string $abstract, callable|string|null $concrete = null): void
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }

        $this->bindings[$abstract] = $concrete;
        $this->singletons[$abstract] = true;
        unset($this->scoped[$abstract], $this->instances[$abstract], $this->scopedInstances[$abstract]);
    }

    /**
     * Registers a service that is shared only within the current request.
     *
     * @param callable|string|null $concrete A class name, a factory that receives the container,
     *                                       or null to create $abstract itself.
     */
    public function scoped(string $abstract, callable|string|null $concrete = null): void
    {
        if ($concrete === null) {
            $concrete = $abstract;
        }

        $this->bindings[$abstract] = $concrete;
        $this->singletons[$abstract] = false;
        $this->scoped[$abstract] = true;
        unset($this->instances[$abstract], $this->scopedInstances[$abstract]);
    }

    /**
     * Returns the service, creating it when there is no shared instance. A class that was not
     * registered is created from the types of its constructor parameters.
     *
     * @throws ReflectionException When the class does not exist.
     * @throws Exception When the class is not instantiable or a parameter has no single named type.
     */
    public function make(string $abstract): mixed
    {
        if (($this->scoped[$abstract] ?? false) && isset($this->scopedInstances[$abstract])) {
            return $this->scopedInstances[$abstract];
        }

        // Check if we have a singleton instance
        if (($this->singletons[$abstract] ?? false) && isset($this->instances[$abstract])) {
            return $this->instances[$abstract];
        }

        // Get the concrete implementation
        $concrete = $this->bindings[$abstract] ?? $abstract;

        // If concrete is a callable, call it
        if (is_callable($concrete)) {
            $instance = $concrete($this);
        } else {
            /** @var class-string $concreteClass */
            $concreteClass = $concrete;
            $instance = $this->build($concreteClass);
        }

        // Store singleton instances
        if ($this->singletons[$abstract] ?? false) {
            /** @var object $instance */
            $this->instances[$abstract] = $instance;
        }

        if ($this->scoped[$abstract] ?? false) {
            /** @var object $instance */
            $this->scopedInstances[$abstract] = $instance;
        }

        return $instance;
    }

    /**
     * Clears request-scoped services and resets opted-in persistent services.
     *
     * @internal Called by App after every request.
     */
    public function flushRequestScope(): void
    {
        /** @var array<int, true> $reset */
        $reset = [];

        foreach ([$this->instances, $this->scopedInstances] as $services) {
            foreach ($services as $service) {
                if (!$service instanceof Resettable) {
                    continue;
                }

                $objectId = spl_object_id($service);

                if (isset($reset[$objectId])) {
                    continue;
                }

                $service->reset();
                $reset[$objectId] = true;
            }
        }

        $this->scopedInstances = [];
    }

    /**
     * Whether the service was registered. A class that make() would create without a
     * registration gives false.
     */
    public function has(string $abstract): bool
    {
        return array_key_exists($abstract, $this->bindings) || array_key_exists($abstract, $this->instances);
    }

    /**
     * Creates the class, resolving each constructor parameter from the container by its type.
     *
     * @param class-string $concrete
     * @throws ReflectionException When the class does not exist.
     * @throws Exception When the class is not instantiable or a parameter has no single named type.
     */
    private function build(string $concrete): object
    {
        $reflection = new ReflectionClass($concrete);

        if (!$reflection->isInstantiable()) {
            throw new Exception("Class {$concrete} is not instantiable");
        }

        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            return new $concrete();
        }

        $parameters = $constructor->getParameters();
        $dependencies = [];

        foreach ($parameters as $parameter) {
            $type = $parameter->getType();

            if ($type === null || !$type instanceof \ReflectionNamedType) {
                throw new Exception("Cannot resolve parameter {$parameter->getName()} in class {$concrete}");
            }

            $typeName = $type->getName();
            $dependencies[] = $this->make($typeName);
        }

        return $reflection->newInstanceArgs($dependencies);
    }
}
