<?php
namespace Taphra;

/**
 * Synchronous event bus.
 *
 * Usage:
 *   // Subscribe
 *   Event::on('user.created', function($user) { ... });
 *
 *   // Emit (all listeners called synchronously in registration order)
 *   Event::emit('user.created', $user);
 *
 *   // Remove a specific listener
 *   $listener = function($user) { ... };
 *   Event::on('user.created', $listener);
 *   Event::off('user.created', $listener);
 *
 *   // Remove all listeners for an event
 *   Event::off('user.created');
 *
 *   // Wildcard: prefix.* matches prefix.foo, prefix.bar, …
 *   Event::on('user.*', function($payload) { ... });
 */
class Event
{
    /** @var array<string, callable[]> */
    private static $listeners = [];

    /**
     * Meta-listeners called for every emitted event regardless of name.
     * Each callable receives ($eventName, $payload).
     *
     * @var callable[]
     */
    private static $metaListeners = [];

    /**
     * Register a listener for the given event name.
     * Supports wildcard suffix: 'model.*' matches 'model.saved', 'model.deleted', …
     *
     * @param string   $event
     * @param callable $listener
     */
    public static function on(string $event, callable $listener): void
    {
        self::$listeners[$event][] = $listener;
    }

    /**
     * Register a meta-listener called for every emitted event.
     * Unlike on(), the listener receives the event name as its first argument:
     *   function(string $event, $payload): void
     *
     * Useful for cross-cutting concerns (cache invalidation, audit logging, …)
     * that need to react to all events without enumerating them individually.
     *
     * @param callable $listener  Receives (string $event, mixed $payload).
     */
    public static function onAny(callable $listener): void
    {
        self::$metaListeners[] = $listener;
    }

    /**
     * Remove a specific listener, or all listeners for an event.
     *
     * @param string        $event
     * @param callable|null $listener  If null, all listeners for $event are removed.
     */
    public static function off(string $event, ?callable $listener = null): void
    {
        if ($listener === null) {
            unset(self::$listeners[$event]);
            return;
        }

        if (!isset(self::$listeners[$event])) {
            return;
        }

        self::$listeners[$event] = array_values(
            array_filter(self::$listeners[$event], function ($l) use ($listener) {
                return $l !== $listener;
            })
        );

        if (empty(self::$listeners[$event])) {
            unset(self::$listeners[$event]);
        }
    }

    /**
     * Emit an event, calling all matching listeners synchronously.
     *
     * Listeners receive $payload as their sole argument. If $payload is an
     * array it is spread as individual arguments.
     *
     * @param string $event
     * @param mixed  $payload
     * @return int   Number of listeners called
     */
    public static function emit(string $event, mixed $payload = null): int
    {
        $called = 0;

        foreach (self::$listeners as $pattern => $listeners) {
            if (!self::matches($pattern, $event)) {
                continue;
            }
            foreach ($listeners as $listener) {
                if (is_array($payload)) {
                    $listener(...array_values($payload));
                } else {
                    $listener($payload);
                }
                $called++;
            }
        }

        foreach (self::$metaListeners as $metaListener) {
            $metaListener($event, $payload);
        }

        return $called;
    }

    /**
     * Return all currently registered event names (for debugging/tooling).
     *
     * @return string[]
     */
    public static function registered(): array
    {
        return array_keys(self::$listeners);
    }

    /** @var array<string, list<callable>>|null listeners registered at boot (see resetToBoot()) */
    private static $bootListeners = null;

    /**
     * Worker mode: drop listeners added during a request, keep the ones the
     * app registered at boot (service providers, bootstrap.php).
     *
     * RequestState::reset() calls it at the start of every request; the first
     * call records the boot listeners. Meta-listeners (onAny(), the cache's
     * event bridge) are kept.
     */
    public static function resetToBoot(): void
    {
        if (self::$bootListeners === null) {
            self::$bootListeners = self::$listeners;
            return;
        }
        self::$listeners = self::$bootListeners;
    }

    /**
     * Remove every listener for every event (useful in tests).
     */
    public static function flush(): void
    {
        self::$listeners     = [];
        self::$metaListeners = [];
        self::$bootListeners = null;
    }

    // -------------------------------------------------------------------------

    private static function matches(string $pattern, string $event): bool
    {
        if ($pattern === $event) {
            return true;
        }
        // Wildcard: 'user.*' → matches 'user.created', 'user.deleted', …
        if (substr($pattern, -2) === '.*') {
            $prefix = substr($pattern, 0, -1); // 'user.'
            return strpos($event, $prefix) === 0;
        }
        return false;
    }
}
