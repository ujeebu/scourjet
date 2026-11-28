<?php
namespace Taphra\Auth;

/**
 * Shared service locator for Auth package internals.
 *
 * Holds the PSR-16 cache instance used by PasswordReset, EmailVerification,
 * Totp, JwtRevocation, and BackupCodes. Avoids circular dependencies between
 * the Auth facade and its internal classes.
 *
 * In Taphra apps the cache is wired automatically via TaphraCacheAdapter.
 * Standalone usage: call Auth::setCacheDriver($psr16Cache) once at bootstrap.
 */
final class Services
{
    /** @var \Psr\SimpleCache\CacheInterface|null */
    private static ?\Psr\SimpleCache\CacheInterface $cache = null;

    /**
     * Set the PSR-16 cache driver for all Auth internals.
     * Called by Auth::setCacheDriver().
     */
    public static function setCache(\Psr\SimpleCache\CacheInterface $cache): void
    {
        self::$cache = $cache;
    }

    /**
     * Return the active PSR-16 cache, auto-initialising a TaphraCacheAdapter
     * if none has been set (zero-config inside the Taphra framework).
     */
    public static function cache(): \Psr\SimpleCache\CacheInterface
    {
        if (self::$cache === null) {
            self::$cache = new TaphraCacheAdapter();
        }
        return self::$cache;
    }

    /** Reset state between requests (FrankenPHP worker mode / tests). */
    public static function reset(): void
    {
        self::$cache = null;
    }
}
