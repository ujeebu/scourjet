<?php
namespace Taphra\Bus;

use Psr\Container\ContainerInterface;

/**
 * Dispatches command objects to their handlers.
 *
 * A command represents an intent to change state ("RegisterUser", "PlaceOrder").
 * The bus finds the right handler, optionally runs it through middleware, and
 * returns whatever the handler returns (typically a new entity ID or void).
 *
 * ## Handler resolution (in order)
 *
 * 1. Explicit registration via register()
 * 2. Convention, only after setHandlerNamespace(): strip the "Command" suffix,
 *    append "Handler" and look in that namespace ('' = the command's own
 *    namespace), so RegisterUserCommand gives App\Handlers\RegisterUserHandler
 *
 * ## Handler signature
 *
 *   class RegisterUserHandler {
 *       public function handle(RegisterUserCommand $cmd): int { ... }
 *   }
 *
 * The handle() method receives the command and can return any value.
 * Dependencies are injected via the PSR-11 container when one is provided.
 *
 * ## Middleware
 *
 * Any callable with signature fn(object $cmd, callable $next): mixed
 * wraps the handler. Middleware is invoked in LIFO order (last added runs first).
 *
 *   $bus->addMiddleware(function (object $cmd, callable $next): mixed {
 *       $this->logger->info('Dispatching ' . get_class($cmd));
 *       return $next($cmd);
 *   });
 *
 * ## Usage
 *
 *   $bus = new CommandBus($container);
 *   $id  = $bus->dispatch(new RegisterUserCommand('alice@example.com', 'secret'));
 *
 * Wire via a service provider:
 *
 *   $this->app->bind(CommandBus::class, fn($c) => new CommandBus($c));
 */
class CommandBus
{
    /** @var ContainerInterface|null */
    protected $container;

    /** @var array<string, string|callable>  commandClass → handlerClass|callable */
    protected $map = [];

    /** @var callable[] */
    protected $middleware = [];

    /** @var string|null  Namespace to search for handlers; null = convention disabled (require explicit register()) */
    protected $handlerNamespace = null;

    /**
     * Create a bus. Handler classes the container has are taken from it; others
     * are created with new and no arguments. Without a container, all handlers
     * are created with new.
     */
    public function __construct(?ContainerInterface $container = null)
    {
        $this->container = $container;
    }

    /**
     * Explicitly map a command class to a handler class or callable.
     *
     * @param string          $commandClass  Fully-qualified command class name
     * @param string|callable $handler       Handler class name OR callable fn(object): mixed
     */
    public function register(string $commandClass, $handler): void
    {
        $this->map[$commandClass] = $handler;
    }

    /**
     * Add a middleware to the stack. Called in LIFO order (last-in runs outermost).
     *
     * Signature: fn(object $command, callable $next): mixed
     */
    public function addMiddleware(callable $middleware): void
    {
        $this->middleware[] = $middleware;
    }

    /**
     * Opt into convention-based handler resolution.
     *
     * Pass the namespace to search, e.g. 'App\Handlers'.
     * Pass '' to look in the same namespace as the command itself.
     * Without calling this, only explicit register() mappings are used.
     *
     * @param string $ns  e.g. 'App\Handlers', or '' for same-namespace colocation
     */
    public function setHandlerNamespace(string $ns): void
    {
        $this->handlerNamespace = $ns;
    }

    /**
     * Dispatch a command to its handler.
     *
     * @param  object $command
     * @return mixed  Whatever the handler returns
     * @throws HandlerNotFoundException  When no handler can be resolved
     */
    public function dispatch(object $command)
    {
        $handler = $this->resolveHandler($command);
        $chain   = $this->buildChain($handler);
        return $chain($command);
    }

    // ── Resolution ────────────────────────────────────────────────────────────

    /**
     * Resolve the core callable for a command.
     *
     * @throws HandlerNotFoundException
     */
    protected function resolveHandler(object $command): callable
    {
        $class = get_class($command);

        // 1. Explicit map
        if (isset($this->map[$class])) {
            $entry = $this->map[$class];
            if (is_callable($entry)) {
                return $entry;
            }
            // It's a handler class name — instantiate and wrap
            return $this->wrapHandlerObject($this->make($entry));
        }

        // 2. Convention: RegisterUserCommand → RegisterUserHandler
        $handler = $this->resolveByConvention($class);
        if ($handler !== null) {
            return $this->wrapHandlerObject($handler);
        }

        throw new HandlerNotFoundException(
            "No handler found for command " . $class . ". " .
            "Register one via CommandBus::register() or create a " .
            $this->conventionalHandlerClass($class) . " class."
        );
    }

    /**
     * Try to resolve a handler by naming convention.
     *
     * RegisterUserCommand → App\Handlers\RegisterUserHandler
     * (falls back to same namespace as the command)
     */
    protected function resolveByConvention(string $commandClass): ?object
    {
        // Convention is disabled until setHandlerNamespace() is explicitly called.
        if ($this->handlerNamespace === null) {
            return null;
        }

        $basename = $this->stripSuffix($this->classBasename($commandClass), 'Command');

        if ($this->handlerNamespace !== '') {
            // Explicit namespace: App\Handlers\RegisterUserHandler
            $candidate = $this->handlerNamespace . '\\' . $basename . 'Handler';
        } else {
            // '' = same namespace as the command (colocation)
            $ns        = $this->classNamespace($commandClass);
            $candidate = ($ns ? $ns . '\\' : '') . $basename . 'Handler';
        }

        return class_exists($candidate) ? $this->make($candidate) : null;
    }

    /**
     * Return the handler class name the convention would generate (used in error messages).
     */
    protected function conventionalHandlerClass(string $commandClass): string
    {
        $basename = $this->stripSuffix($this->classBasename($commandClass), 'Command');
        $ns       = $this->handlerNamespace ?? $this->classNamespace($commandClass);
        return ($ns ? $ns . '\\' : '') . $basename . 'Handler';
    }

    // ── Middleware chain ──────────────────────────────────────────────────────

    /**
     * Build the middleware-wrapped chain around the core handler callable.
     */
    protected function buildChain(callable $handler): callable
    {
        if (empty($this->middleware)) {
            return $handler;
        }

        $chain = $handler;
        // Wrap in order so the last-added middleware runs outermost (LIFO)
        foreach ($this->middleware as $mw) {
            $chain = static function (object $command) use ($mw, $chain) {
                return $mw($command, $chain);
            };
        }

        return $chain;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Wrap a handler object (class with handle() method) in a callable.
     */
    protected function wrapHandlerObject(object $handler): callable
    {
        return static function (object $command) use ($handler) {
            return $handler->handle($command);
        };
    }

    /**
     * Instantiate a class using the container if available, otherwise plain new.
     */
    protected function make(string $class): object
    {
        if ($this->container !== null && $this->container->has($class)) {
            return $this->container->get($class);
        }
        return new $class();
    }

    /**
     * Remove $suffix from the end of $name when it is there (RegisterUserCommand
     * gives RegisterUser); otherwise return $name unchanged.
     */
    protected function stripSuffix(string $name, string $suffix): string
    {
        $len = strlen($suffix);
        if ($len > 0 && substr($name, -$len) === $suffix) {
            return substr($name, 0, -$len);
        }
        return $name;
    }

    /**
     * Namespace part of a class name, or '' for a class in the global namespace.
     */
    protected function classNamespace(string $class): string
    {
        $pos = strrpos($class, '\\');
        return $pos !== false ? substr($class, 0, $pos) : '';
    }

    /**
     * Class name without its namespace.
     */
    protected function classBasename(string $class): string
    {
        $pos = strrpos($class, '\\');
        return $pos !== false ? substr($class, $pos + 1) : $class;
    }
}
