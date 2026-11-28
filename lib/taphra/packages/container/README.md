# taphra/container

PSR-11 service container and `ServiceProvider` base class for Taphra.

This is a standalone, framework-agnostic package. It has no dependency on `taphra/taphra` core and can be used in any PHP 8.2+ project.

## Requirements

- PHP >= 8.2
- `psr/container` ^2.0

## Installation

```bash
composer require taphra/container
```

## Container

`Taphra\Container\Container` implements `Psr\Container\ContainerInterface`. All bindings are **singletons by default** — the factory is invoked once and the result is cached for subsequent calls.

```php
use Taphra\Container\Container;

$c = new Container();

// Bind a factory (receives the container as its argument)
$c->bind('mailer', fn($c) => new Mailer($c->get('config')));
$c->bind(\Psr\Log\LoggerInterface::class, fn($c) => $c->get('logger'));

// Register a pre-resolved value
$c->instance('db', $existingConnection);

// Resolve
$mailer = $c->get('mailer');   // factory called once; result cached
$c->has('mailer');             // true

// Re-binding invalidates the cached instance
$c->bind('mailer', fn($c) => new MockMailer());
```

**Exceptions:**
- `Taphra\Container\NotFoundException` (implements `Psr\Container\NotFoundExceptionInterface`) — thrown when no binding exists for an ID.
- `Taphra\Container\ContainerException` (implements `Psr\Container\ContainerExceptionInterface`) — wraps any `\Throwable` thrown by a factory.

## ServiceProvider

`Taphra\ServiceProvider` is the standard hook for wiring services into the container at boot time.

```php
use Taphra\ServiceProvider;

class MailerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bind only here — never call $this->app->get()
        $this->app->bind(Mailer::class, fn() => new Mailer(config('mail.dsn')));
    }

    public function boot(): void
    {
        // Safe to resolve here — all providers have completed register()
        $this->app->get(Mailer::class)->setDefaultFrom(config('mail.from'));
    }
}
```

**Two-phase boot:**
1. `register()` — called on every provider first. Bind services; never resolve.
2. `boot()` — called after all `register()` calls complete. Safe to call `$this->app->get()`.

`$this->app` is the `Container` instance passed to the constructor.

## Used by Taphra Core

`taphra/taphra` depends on this package. The framework wires its own services via `Taphra\Container\TaphraContainerFactory` (which lives in core because it references framework-specific classes like the logger, router, and HTTP layer).

`Taphra\ProviderLoader` orchestrates auto-discovery and the two-phase boot of all `ServiceProvider` subclasses found in `app/Providers/` or declared in `app/Config/app.yml`.

## Package Layout

```
packages/container/
  composer.json
  src/
    Container/
      Container.php          # PSR-11 container
      ContainerException.php # Psr\Container\ContainerExceptionInterface
      NotFoundException.php  # Psr\Container\NotFoundExceptionInterface
    ServiceProvider.php      # Abstract base (namespace Taphra\)
```
