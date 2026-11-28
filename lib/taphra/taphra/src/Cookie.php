<?php
namespace Taphra;

/**
 * Static helper for reading and writing HTTP cookies.
 *
 * Wraps PHP's setcookie() with sensible modern defaults (HttpOnly on,
 * SameSite=Lax) and provides a unified interface for cookie operations.
 *
 * Default security settings applied to every set()/delete() call
 * unless overridden via configSecure():
 *   - HttpOnly : true   (inaccessible to JavaScript)
 *   - SameSite : Lax    (CSRF protection for top-level navigations)
 *   - Secure   : false  (set to true in production via configSecure())
 *
 * Usage:
 *   Cookie::set('user_id', '42', 3600);
 *   $id = Cookie::get('user_id');
 *   Cookie::delete('user_id');
 *
 *   // Configure global defaults once in bootstrap:
 *   Cookie::configSecure(true, true, 'Strict');
 */
class Cookie extends TaphraObject
{
    /** @var bool Default Secure flag */
    private static $defaultSecure   = false;
    /** @var bool Default HttpOnly flag */
    private static $defaultHttpOnly = true;
    /** @var string Default SameSite policy (None|Lax|Strict) */
    private static $defaultSameSite = 'Lax';

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Set a cookie.
     *
     * @param  string      $name     Cookie name.
     * @param  string      $value    Cookie value.
     * @param  int         $expiry   Lifetime in seconds from now; 0 = session cookie.
     * @param  string      $path     Cookie path (default '/').
     * @param  string      $domain   Cookie domain; empty = current domain.
     * @param  bool|null   $secure   HTTPS-only; null falls back to configSecure() default.
     * @param  bool|null   $httpOnly Block JS access; null falls back to configSecure() default.
     * @param  string|null $sameSite 'None', 'Lax', or 'Strict'; null uses default.
     * @return bool                  True on success, false if headers already sent.
     */
    public static function set(
        string $name,
        string $value,
        int    $expiry   = 0,
        string $path     = '/',
        string $domain   = '',
        $secure          = null,
        $httpOnly        = null,
        $sameSite        = null
    ): bool {
        if (headers_sent()) {
            return false;
        }
        return setcookie($name, $value, [
            'expires'  => $expiry > 0 ? (time() + $expiry) : 0,
            'path'     => $path,
            'domain'   => $domain,
            'secure'   => $secure   !== null ? (bool) $secure   : self::$defaultSecure,
            'httponly' => $httpOnly !== null ? (bool) $httpOnly : self::$defaultHttpOnly,
            'samesite' => $sameSite !== null ? (string) $sameSite : self::$defaultSameSite,
        ]);
    }

    /**
     * Read a cookie value.
     *
     * @param  string $name    Cookie name.
     * @param  mixed  $default Returned when the cookie is not present.
     * @return mixed
     */
    public static function get(string $name, mixed $default = null): mixed
    {
        return $_COOKIE[$name] ?? $default;
    }

    /**
     * Check whether a cookie is set.
     *
     * @param  string $name Cookie name.
     * @return bool
     */
    public static function has(string $name): bool
    {
        return isset($_COOKIE[$name]);
    }

    /**
     * Delete a cookie by sending an expired Set-Cookie header.
     *
     * The $path and $domain must match those used when the cookie was originally set;
     * otherwise the browser will not remove it.
     *
     * @param  string $name   Cookie name.
     * @param  string $path   Must match the path the cookie was set with.
     * @param  string $domain Must match the domain the cookie was set with.
     * @return bool           False only if headers were already sent.
     */
    public static function delete(string $name, string $path = '/', string $domain = ''): bool
    {
        unset($_COOKIE[$name]);
        if (headers_sent()) {
            return false;
        }
        return setcookie($name, '', [
            'expires'  => time() - 3600,
            'path'     => $path,
            'domain'   => $domain,
            'secure'   => self::$defaultSecure,
            'httponly' => self::$defaultHttpOnly,
            'samesite' => self::$defaultSameSite,
        ]);
    }

    /**
     * Delete all cookies associated with a given domain.
     *
     * @param  string $domain Domain whose cookies should be cleared.
     * @param  string $path   Cookie path (default '/').
     * @return void
     */
    public static function deleteByDomain(string $domain, string $path = '/'): void
    {
        foreach (array_keys($_COOKIE) as $name) {
            self::delete($name, $path, $domain);
        }
    }

    /**
     * Delete all cookies set on a specific path.
     *
     * @param  string $path Cookie path.
     * @return void
     */
    public static function deleteByPath(string $path): void
    {
        foreach (array_keys($_COOKIE) as $name) {
            self::delete($name, $path);
        }
    }

    /**
     * Extend the lifetime of an existing cookie by re-setting it with a new expiry.
     *
     * Reads the current value from $_COOKIE; if the cookie is absent this is a no-op.
     *
     * @param  string $name    Cookie name.
     * @param  int    $seconds New lifetime in seconds from now.
     * @param  string $path    Cookie path (must match the original).
     * @param  string $domain  Cookie domain (must match the original).
     * @return bool            False if the cookie does not exist or headers are sent.
     */
    public static function setExpiry(
        string $name,
        int    $seconds,
        string $path   = '/',
        string $domain = ''
    ): bool {
        if (!isset($_COOKIE[$name])) {
            return false;
        }
        return self::set($name, (string) $_COOKIE[$name], $seconds, $path, $domain);
    }

    /**
     * Configure global security defaults for all subsequent cookie operations.
     *
     * Call once in application bootstrap, e.g. in indexcommon.php:
     *   Cookie::configSecure(true, true, 'Strict');
     *
     * @param  bool   $secure   Require HTTPS for all cookies.
     * @param  bool   $httpOnly Block JavaScript access.
     * @param  string $sameSite SameSite policy: 'None', 'Lax', or 'Strict'.
     * @return void
     */
    public static function configSecure(
        bool   $secure   = true,
        bool   $httpOnly = true,
        string $sameSite = 'Lax'
    ): void {
        self::$defaultSecure   = $secure;
        self::$defaultHttpOnly = $httpOnly;
        self::$defaultSameSite = $sameSite;
    }
}
