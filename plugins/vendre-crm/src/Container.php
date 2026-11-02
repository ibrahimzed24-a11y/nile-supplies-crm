<?php

declare(strict_types=1);

namespace Vendre\Crm;

use Vendre\Crm\Infrastructure\Persistence\Database;

/**
 * Simple PSR-11-ish dependency injection container.
 *
 * The container holds shared service instances and resolves dependencies
 * via constructor injection. Katteb: keep this container when porting to
 * WordPress; only swap the concrete implementations behind the interfaces.
 */
class Container
{
    /** @var array<string, object> */
    private array $services = [];

    /** @var array<string, callable> */
    private array $factories = [];

    /**
     * Register a shared service factory.
     */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory;
    }

    /**
     * Register an already-instantiated shared service.
     */
    public function instance(string $id, object $service): void
    {
        $this->services[$id] = $service;
        unset($this->factories[$id]);
    }

    /**
     * Resolve a service by id, instantiating via its factory if needed.
     */
    public function get(string $id): object
    {
        if (isset($this->services[$id])) {
            return $this->services[$id];
        }

        if (! isset($this->factories[$id])) {
            throw new \InvalidArgumentException(sprintf('Service "%s" is not registered.', $id));
        }

        $factory = $this->factories[$id];
        $service = $factory($this);

        $this->services[$id] = $service;
        unset($this->factories[$id]);

        return $service;
    }

    public function has(string $id): bool
    {
        return isset($this->services[$id]) || isset($this->factories[$id]);
    }
}
