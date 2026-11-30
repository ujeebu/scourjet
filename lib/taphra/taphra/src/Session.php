<?php
namespace Taphra;

use Taphra\Session\DatabaseSession;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * Static facade for PHP session management.
 *
 * All values are stored under a private master key (`_Taphra_`) to avoid
 * collisions with other packages that write to `$_SESSION` directly.
 *
 * Supported storage backends (configured via `app.yml` `session.method`):
 *   - `file`     — default PHP file sessions (no configuration needed)
 *   - `database` — custom save handler backed by a database table;
 *                  see `Session\DatabaseSession` and `app.session.config`
 *
 * ## Typical usage
 *
 *   Session::start();
 *   Session::set('user_id', 42);
 *   $id = Session::get('user_id');       // 42
 *   Session::exists('user_id');          // true
 *   Session::delete('user_id');
 *   Session::regenerateId();             // call after login to prevent fixation
 *   Session::destroy();
 *
 * ## Session timeout
 *
 * Resolved in this order (first non-zero value wins):
 *   1. `app.session.timeout` in `app.yml`
 *   2. `session.cookie_lifetime` in php.ini
 *   3. `session.gc_maxlifetime` in php.ini
 *   4. 3600 seconds (hard fallback)
 *
 * @todo Support Memcache session backend (symmetric with DatabaseSession).
 */
class Session extends TaphraObject
{
    /**
     * Master namespace key used to isolate all Taphra session values inside
     * `$_SESSION`.  Prevents collisions with third-party code.
     *
     * @var string
     */
    protected static $masterKey = '_Taphra_';

    /**
     * Constructor — private; use Session::start() to initialise.
     *
     * Configures the session timeout and, when `app.session.method` is
     * `database`, registers the custom save handler before `session_start()`
     * is called.
     */
    protected function __construct()
    {
        $type    = Config::get('app.session.method');
        $timeout = $this->getTimeout();

        // Suppress header warnings in CLI / test environments
        @ini_set('session.cookie_lifetime', $timeout);
        @ini_set('session.gc_maxlifetime',  $timeout);

        if ($type === 'database') {
            $dbConnection = Config::get('app.session.config');
            if (!$dbConnection) {
                throw new TaphraException(
                    'No database config entry specified in session entry on app.yml'
                );
            }

            $handler = new DatabaseSession($dbConnection, $timeout);

            // The handler object (not separate callbacks) so PHP also calls
            // validateId(): strict mode then refuses IDs the store never issued.
            session_set_save_handler($handler, true);
        }
    }

    /**
     * Resolve the effective session timeout in seconds.
     *
     * Checks `app.session.timeout`, then `session.cookie_lifetime`, then
     * `session.gc_maxlifetime`, then falls back to 3600.
     *
     * @return int  Timeout in seconds.
     */
    protected function getTimeout(): int
    {
        $seconds = (int) Config::get('app.session.timeout', 0);

        if (!$seconds) {
            $seconds = (int) ini_get('session.cookie_lifetime');
        }
        if (!$seconds) {
            $seconds = (int) ini_get('session.gc_maxlifetime');
        }
        if (!$seconds) {
            $seconds = 3600;
        }

        return $seconds;
    }

    // ── Lifecycle ─────────────────────────────────────────────────────────────

    /**
     * Initialise the session (calls the constructor if not yet done) and
     * start or resume the PHP session.
     *
     * Safe to call multiple times — returns true immediately when a session
     * is already active.
     *
     * @return bool  True on success, false on failure.
     */
    public static function start(): bool
    {
        self::getInstance();  // triggers constructor / backend registration

        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        self::applyCookieSettings();
        if (!@session_start()) {
            return false;
        }
        Http\FormFlash::age();
        return true;
    }

    /**
     * Resume the visitor's session when the request carries a session cookie;
     * start nothing otherwise (a visitor without one has no session data).
     *
     * Readers (get(), CSRF checks, flashed form errors) call this, so pages
     * that only read never create a session for anonymous visitors.
     *
     * @return bool  True when a session is active afterwards.
     */
    public static function resume(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }
        $name = session_name();
        if (!is_string($name) || !isset($_COOKIE[$name])) {
            return false;
        }
        return self::start();
    }

    /**
     * Safe session settings, applied before every session_start():
     *
     *   - session.use_strict_mode: an ID the server never issued is refused,
     *     so an attacker cannot plant a known session ID (fixation);
     *   - cookies only (no session IDs in URLs);
     *   - the cookie is HttpOnly, SameSite=Lax, and Secure on HTTPS.
     *
     * app.session.cookie (lifetime, path, domain, secure, httponly, samesite)
     * overrides the cookie values.
     */
    public static function applyCookieSettings(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || headers_sent()) {
            return;
        }
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.use_trans_sid', '0');

        $current = session_get_cookie_params();
        $params  = [
            'lifetime' => $current['lifetime'],
            'path'     => $current['path'],
            'domain'   => $current['domain'],
            'secure'   => \Taphra\Http\SecurityHeadersMiddleware::isHttps($_SERVER),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        $configured = Config::get('app.session.cookie', []);
        if (is_array($configured)) {
            foreach (['lifetime', 'path', 'domain', 'secure', 'httponly', 'samesite'] as $key) {
                if (array_key_exists($key, $configured)) {
                    $params[$key] = $configured[$key];
                }
            }
        }
        @session_set_cookie_params($params);
    }

    /**
     * Regenerate the session ID and delete the old session file.
     *
     * Call after a privilege change (login, role escalation) to prevent
     * session-fixation attacks.
     *
     * @return bool
     */
    public static function regenerateId(): bool
    {
        return session_regenerate_id(true);
    }

    /**
     * Destroy the active session: unset all variables and delete the storage.
     *
     * @return bool
     */
    public static function destroy(): bool
    {
        session_unset();
        return session_destroy();
    }

    // ── Read / write ──────────────────────────────────────────────────────────

    /**
     * Store a value in the session under the given key.
     *
     * The value is stored inside the Taphra master namespace and does not
     * affect keys set by other code that writes to `$_SESSION` directly.
     * Starts the session when none is active, so the value is kept.
     *
     * @param  string $key
     * @param  mixed  $val  Any serialisable value.
     * @return mixed        The stored value (for chaining / assignment).
     */
    public static function set(string $key, mixed $val): mixed
    {
        self::start();
        $_SESSION[static::$masterKey][$key] = $val;
        return $val;
    }

    /**
     * Retrieve a value from the session, or return $default if not set.
     *
     * Uses array_key_exists so that explicitly stored falsy values (0, false,
     * '', [], null) are returned correctly rather than falling through to
     * $default.
     *
     * @param  string $key
     * @param  mixed  $default  Returned when the key is absent.
     * @return mixed
     */
    public static function get(string $key, mixed $default = null): mixed
    {
        self::resume();
        $bag = $_SESSION[static::$masterKey] ?? [];
        return array_key_exists($key, $bag) ? $bag[$key] : $default;
    }

    /**
     * Return true when the key exists in the session (regardless of its value).
     *
     * @param  string $key
     * @return bool
     */
    public static function exists(string $key): bool
    {
        self::resume();
        return isset($_SESSION[static::$masterKey][$key]);
    }

    /**
     * Remove a single key from the session.
     *
     * @param  string $key
     * @return bool  Always true.
     */
    public static function delete(string $key): bool
    {
        self::resume();
        unset($_SESSION[static::$masterKey][$key]);
        return true;
    }

    // ── Introspection ─────────────────────────────────────────────────────────

    /**
     * Return the current session ID, or an empty string when no session is active.
     *
     * @return string
     */
    public static function sessionId(): string
    {
        return session_id();
    }

    /**
     * Return the raw PHP session status constant.
     *
     * @return int  One of PHP_SESSION_DISABLED, PHP_SESSION_NONE, PHP_SESSION_ACTIVE.
     */
    public static function status(): int
    {
        return session_status();
    }

    /**
     * Return true when a session is currently active (started and not destroyed).
     *
     * @return bool
     */
    public static function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }
}
