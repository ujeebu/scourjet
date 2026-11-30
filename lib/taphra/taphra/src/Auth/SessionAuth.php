<?php
namespace Taphra\Auth;

/**
 * Session-backed authentication driver.
 *
 * Stores the authenticated user array in $_SESSION under a configurable key.
 * Zero external dependencies — suitable for traditional server-rendered apps.
 *
 * Configuration (passed to the constructor or read from app.yml):
 *   new SessionAuth(['session_key' => '_tphr_user'])
 *
 * Session fixation is mitigated by regenerating the session ID on login.
 */
class SessionAuth implements AuthInterface
{
    /** @var string $_SESSION key used to store user data */
    private string $sessionKey;

    /**
     * {@inheritdoc}
     *
     * Starts the session if not already active, regenerates the session ID
     * to mitigate session fixation attacks, then stores the user array.
     */
    public function login(array $user): void
    {
        $this->startSession();
        session_regenerate_id(true);
        $_SESSION[$this->sessionKey] = $user;
    }

    /**
     * {@inheritdoc}
     *
     * Removes the user data from the session and gives the session a new ID,
     * so a session ID seen while logged in is useless afterwards. Other session
     * data (flash messages, CSRF tokens) is kept.
     */
    public function logout(): void
    {
        $this->startSession();
        unset($_SESSION[$this->sessionKey]);
        if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            session_regenerate_id(true);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function check(): bool
    {
        $this->startSession();
        return !empty($_SESSION[$this->sessionKey]);
    }

    /**
     * {@inheritdoc}
     */
    public function user(?string $field = null)
    {
        $this->startSession();
        $data = $_SESSION[$this->sessionKey] ?? null;
        if ($data === null) {
            return null;
        }
        if ($field !== null) {
            return $data[$field] ?? null;
        }
        return $data;
    }

    // -------------------------------------------------------------------------
    // Remember-me
    // -------------------------------------------------------------------------

    /**
     * Log in and set a persistent remember-me cookie.
     *
     * The generated token is returned so the application can store its hash
     * in the database (associated with the user). Taphra does not dictate the
     * storage schema — pass a $store callback that persists [token, user_id, expires_at].
     *
     * Example:
     *   $token = Auth::driver()->loginWithRemember($user, 30, function ($token, $user) {
     *       (new RememberTokenDataStore())->save([
     *           'user_id'    => $user['id'],
     *           'token_hash' => hash('sha256', $token),
     *           'expires_at' => date('Y-m-d H:i:s', time() + 86400 * 30),
     *       ]);
     *   });
     *
     * @param  array         $user     Authenticated user array
     * @param  int           $days     Cookie lifetime in days
     * @param  callable|null $store    fn(string $token, array $user): void — persist the token
     * @return string                  The raw token (also stored in the cookie)
     */
    public function loginWithRemember(array $user, int $days = 30, ?callable $store = null): string
    {
        $this->login($user);

        $token  = bin2hex(random_bytes(32));
        $expiry = time() + 86400 * $days;

        setcookie($this->rememberCookieName, $token, $this->cookieOptions($expiry));

        if ($store !== null) {
            $store($token, $user);
        }

        return $token;
    }

    /**
     * Attempt to resume a session from the remember-me cookie.
     *
     * Call once near the top of the request lifecycle (e.g. in middleware or
     * indexcommon.php) before any Auth::check() calls.
     *
     * $userResolver receives the raw cookie token and must return the user
     * array if the token is valid, or null/false if not.
     *
     * Pass $rotateStore to enable token rotation: the cookie is replaced with a
     * fresh token on every successful resume, limiting the damage window if a
     * cookie is stolen. The callback receives the new token, the old token, and
     * the user so the application can swap the record in its database.
     *
     * Example (with rotation):
     *   Auth::resumeFromRemember(
     *       function ($token) {
     *           $row = (new RememberTokenDataStore())->findOne([
     *               'token_hash' => hash('sha256', $token),
     *           ]);
     *           if (!$row || strtotime($row['expires_at']) < time()) {
     *               return null;
     *           }
     *           return (new UserDataStore())->findById($row['user_id'])?->toArray();
     *       },
     *       function ($newToken, $oldToken, $user) {
     *           (new RememberTokenDataStore())->updateWhere(
     *               ['token_hash' => hash('sha256', $oldToken)],
     *               ['token_hash' => hash('sha256', $newToken),
     *                'expires_at' => date('Y-m-d H:i:s', time() + 86400 * 30)]
     *           );
     *       }
     *   );
     *
     * @param  callable      $userResolver  fn(string $token): array|null
     * @param  callable|null $rotateStore   fn(string $newToken, string $oldToken, array $user): void
     * @param  int           $days          New cookie lifetime when rotating (default: 30)
     * @return bool                         true if a session was resumed
     */
    public function resumeFromRemember(
        callable $userResolver,
        ?callable $rotateStore = null,
        int $days = 30
    ): bool {
        if ($this->check()) {
            return true; // already authenticated
        }

        $oldToken = $_COOKIE[$this->rememberCookieName] ?? null;
        if (empty($oldToken)) {
            return false;
        }

        $user = $userResolver($oldToken);
        if (empty($user)) {
            $this->forgetRemember();
            return false;
        }

        $this->login($user);

        if ($rotateStore !== null) {
            $newToken = bin2hex(random_bytes(32));
            $expiry   = time() + 86400 * $days;
            setcookie($this->rememberCookieName, $newToken, $this->cookieOptions($expiry));
            $rotateStore($newToken, $oldToken, $user);
        }

        return true;
    }

    /**
     * Delete the remember-me cookie (call on logout).
     */
    public function forgetRemember(): void
    {
        setcookie($this->rememberCookieName, '', $this->cookieOptions(time() - 3600));
        unset($_COOKIE[$this->rememberCookieName]);
    }

    // -------------------------------------------------------------------------

    /** @var string Name of the remember-me cookie. */
    private string $rememberCookieName;

    /**
     * Explicit secure flag, or null to auto-detect from HTTPS server var.
     * @var bool|null
     */
    private ?bool $secure;

    /**
     * @param array $config Supported keys:
     *                        'session_key'       (default '_tphr_user')
     *                        'remember_cookie'   (default '_tphr_remember')
     *                        'secure'            (default null — auto-detects HTTPS)
     */
    public function __construct(array $config = [])
    {
        $this->sessionKey         = $config['session_key']     ?? '_tphr_user';
        $this->rememberCookieName = $config['remember_cookie'] ?? '_tphr_remember';
        $this->secure             = isset($config['secure']) ? (bool) $config['secure'] : null;
    }

    /**
     * Build the setcookie() options array with the secure flag resolved.
     *
     * When 'secure' was not set explicitly in the constructor, it is derived
     * from the current request: true when the connection is HTTPS (directly,
     * or X-Forwarded-Proto: https from a proxy in app.trusted_proxies), false
     * over plain HTTP. This means remember-me cookies are automatically marked
     * secure in production and still work during local HTTP development.
     */
    private function cookieOptions(int $expiry): array
    {
        return [
            'expires'  => $expiry,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            // The same HTTPS detection as the session cookie: X-Forwarded-Proto
            // counts only from app.trusted_proxies.
            'secure'   => $this->secure
                ?? \Taphra\Http\SecurityHeadersMiddleware::isHttps($_SERVER),
        ];
    }

    /**
     * Start the PHP session if it has not been started yet.
     */
    private function startSession(): void
    {
        // Through Session::start(), so the configured save handler (database
        // sessions) and the safe cookie settings apply here too.
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            \Taphra\Session::start();
        }
    }
}
