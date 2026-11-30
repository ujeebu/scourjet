<?php
namespace Taphra\Container;

use Psr\Container\ContainerInterface;

/**
 * PSR-11 service container for Taphra.
 *
 * All bindings are singletons by default — the factory is called once
 * and the result is cached in $instances for subsequent calls.
 *
 * Usage:
 *   $c = new Container();
 *   $c->bind('mailer', fn($c) => new Mailer($c->get('config')));
 *   $c->instance('db', $existingConnection);
 *   $service = $c->get('mailer');
 *   $c->has('mailer'); // true
 */
class Container implements ContainerInterface
{
    /** @var array<string, callable> */
    private array $bindings = [];

    /** @var array<string, mixed> */
    private array $instances = [];

    /**
     * Register a factory callable for the given identifier.
     * The factory receives the container itself as its sole argument.
     */
    public function bind(string $id, callable $factory): self
    {
        $this->bindings[$id] = $factory;
        // Invalidate any previously cached instance so the new binding takes effect.
        unset($this->instances[$id]);
        return $this;
    }

    /**
     * Register a pre-resolved value directly (no factory needed).
     */
    public function instance(string $id, mixed $value): self
    {
        $this->instances[$id] = $value;
        unset($this->bindings[$id]);
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $id): mixed
    {
        // array_key_exists, not isset: a null or false service is still a resolved service.
        if (array_key_exists($id, $this->instances)) {
            return $this->instances[$id];
        }

        if (isset($this->bindings[$id])) {
            try {
                $this->instances[$id] = ($this->bindings[$id])($this);
            } catch (\Throwable $e) {
                throw new ContainerException(
                    "Error resolving '$id': " . $e->getMessage(),
                    (int) $e->getCode(),
                    $e
                );
            }
            return $this->instances[$id];
        }

        throw new NotFoundException("No binding registered for: $id");
    }

    /**
     * {@inheritdoc}
     */
    public function has(string $id): bool
    {
        return isset($this->bindings[$id]) || array_key_exists($id, $this->instances);
    }
}
