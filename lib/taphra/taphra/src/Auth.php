<?php
namespace Taphra;

/**
 * Application authentication facade.
 *
 * Delegates all operations to a configured driver that implements AuthInterface.
 * Ships with two built-in drivers:
 *
 *   - Taphra\Auth\SessionAuth — session-backed auth (default, zero dependencies)
 *   - Taphra\Auth\JwtAuth    — stateless JWT tokens (requires firebase/php-jwt)
 *
 * ## Configuration (app/Config/app.yml)
 *
 *   auth:
 *     driver: session          # 'session' or 'jwt'
 *     session_key: _wa_user    # SessionAuth: $_SESSION key for user data
 *     jwt_secret: "${JWT_SECRET}"   # JwtAuth: signing secret
 *     jwt_algo:   HS256        # JwtAuth: algorithm
 *     jwt_ttl:    3600         # JwtAuth: token lifetime in seconds
 *
 * ## Usage
 *
 *   // In bootstrap or middleware — set the driver once:
 *   Auth::setDriver(new \Taphra\Auth\SessionAuth());
 *
 *   // Login
 *   Auth::login(['id' => 1, 'name' => 'Alice', 'role' => 'admin']);
 *
 *   // Check
 *   if (Auth::check()) { ... }
 *
 *   // Read user data
 *   $user = Auth::user();
 *   $id   = Auth::id();
 *
 *   // Logout
 *   Auth::logout();
 *
 * ## OAuth / SAML integration
 *
 * For OAuth 2.0 use league/oauth2-client:
 *   After the provider's callback delivers a user array, call Auth::login($user).
 *
 * For SAML use simplesamlphp/simplesamlphp:
 *   After asserting the SAML response, call Auth::login($attributeArray).
 *
 * Both patterns slot into Auth::login() — the framework does not bundle these
 * libraries to avoid version lock-in.
 */
class Auth extends TaphraObject
{
    /** @var Auth\AuthInterface|null */
    private static $driver = null;

    // -------------------------------------------------------------------------
    // Driver management
    // -------------------------------------------------------------------------

    /**
     * Set the authentication driver.
     *
     * Call once during application bootstrap (or in a middleware).
     *
     * @param  Auth\AuthInterface $driver
     * @return void
     */
    public static function setDriver(Auth\AuthInterface $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Set the PSR-16 cache driver used by Auth internals.
     *
     * Required for standalone usage outside the Taphra framework.
     * Pass any PSR-16 `CacheInterface` implementation (Redis, APCu, etc.).
     *
     *   // Bootstrap (standalone app):
     *   Auth::setCacheDriver(new \Symfony\Component\Cache\Psr16Cache($redisAdapter));
     *
     * Inside Taphra apps the cache is wired automatically — no call needed.
     *
     * @param \Psr\SimpleCache\CacheInterface $cache
     */
    public static function setCacheDriver(\Psr\SimpleCache\CacheInterface $cache): void
    {
        Auth\Services::setCache($cache);
    }

    /**
     * Return the active driver, auto-initialising SessionAuth if none was set.
     *
     * @return Auth\AuthInterface
     */
    public static function driver(): Auth\AuthInterface
    {
        if (self::$driver === null) {
            self::$driver = new Auth\SessionAuth();
        }
        return self::$driver;
    }

    // -------------------------------------------------------------------------
    // Auth facade — delegates to the active driver
    // -------------------------------------------------------------------------

    /**
     * Authenticate a user for the current request/session.
     *
     * $user should be an associative array with at least an 'id' key.
     * All fields are stored and retrievable via user() or user('field').
     *
     * @param  array $user Associative array of user attributes.
     * @return void
     */
    public static function login(array $user): void
    {
        self::driver()->login($user);
    }

    /**
     * Terminate the current authentication session.
     *
     * @return void
     */
    public static function logout(): void
    {
        self::driver()->logout();
    }

    // -------------------------------------------------------------------------
    // JWT revocation
    // -------------------------------------------------------------------------

    /**
     * Add a token to the revocation blacklist (JwtAuth — cache-backed).
     *
     * Call on logout, password change, or account suspension. Set $ttl to the
     * token's remaining lifetime so the entry expires naturally.
     *
     *   $jti = Auth::user('jti');
     *   $ttl = max(0, (int) Auth::user('exp') - time());
     *   Auth::revokeToken($jti, $ttl);
     *
     * JwtAuth checks the revocation list automatically on every request — no
     * manual isTokenRevoked() call is needed in normal auth flows.
     *
     * @param string $jti The `jti` claim value from the decoded token payload.
     * @param int    $ttl Seconds until the blacklist entry expires (= token's remaining lifetime).
     */
    public static function revokeToken(string $jti, int $ttl): void
    {
        Auth\JwtRevocation::revoke($jti, $ttl);
    }

    /**
     * Return true if the given jti has been revoked.
     *
     * JwtAuth calls this automatically — you only need it for out-of-band checks.
     */
    public static function isTokenRevoked(string $jti): bool
    {
        return Auth\JwtRevocation::isRevoked($jti);
    }

    // -------------------------------------------------------------------------
    // Policy shortcuts
    // -------------------------------------------------------------------------

    /**
     * Return true if the current user is permitted to perform $ability on $resource.
     *
     * Shorthand for PolicyGate::check() — usable anywhere, not just in controllers.
     *
     *   if (Auth::can('update', 'Post', $post)) { ... }
     *
     * @param  string $ability   Policy method name (e.g. 'update')
     * @param  string $policy    Resource name (e.g. 'Post') or fully-qualified policy class
     * @param  mixed  $resource  Resource passed to the policy method (optional)
     */
    public static function can(string $ability, string $policy, mixed $resource = null): bool
    {
        return Auth\PolicyGate::check($ability, $policy, $resource);
    }

    /**
     * Return true if the current user is NOT permitted to perform $ability on $resource.
     *
     *   if (Auth::cannot('delete', 'Post', $post)) {
     *       return $this->apiError(403, 'Forbidden');
     *   }
     */
    public static function cannot(string $ability, string $policy, mixed $resource = null): bool
    {
        return !self::can($ability, $policy, $resource);
    }

    /**
     * Issue a signed JWT for the given user payload (JwtAuth driver only).
     *
     * Call this after verifying credentials to get the token string to return
     * to the client. Throws if the active driver is not JwtAuth.
     *
     *   $token = Auth::issueToken(['id' => 1, 'role' => 'admin']);
     *
     * @param  array $user User payload to encode.
     * @return string      Signed JWT.
     * @throws TaphraException with HTTP 500 if the driver is not JwtAuth.
     */
    public static function issueToken(array $user): string
    {
        $driver = self::driver();
        if (!$driver instanceof Auth\JwtAuth) {
            throw new Auth\AuthException('issueToken() requires JwtAuth driver.');
        }
        return $driver->issue($user);
    }

    /**
     * Determine whether a user is currently authenticated.
     *
     * @return bool
     */
    public static function check(): bool
    {
        return self::driver()->check();
    }

    /**
     * Determine whether the current visitor is a guest (not authenticated).
     *
     * @return bool
     */
    public static function guest(): bool
    {
        return !self::driver()->check();
    }

    /**
     * Return the authenticated user's data array, or null if not logged in.
     *
     * @param  string|null $field Return a specific field instead of the full array.
     * @return mixed
     */
    public static function user(?string $field = null)
    {
        return self::driver()->user($field);
    }

    /**
     * Return the authenticated user's ID, or null if not logged in.
     *
     * Shorthand for Auth::user('id').
     *
     * @return mixed
     */
    public static function id()
    {
        return self::driver()->user('id');
    }

    /**
     * Require authentication — throw an exception if no user is logged in.
     *
     * @return array The authenticated user array.
     * @throws TaphraException with HTTP 401 code.
     */
    public static function require(): array
    {
        if (!self::check()) {
            throw new \Taphra\Exceptions\UnauthorizedException('Authentication required.');
        }
        return self::user();
    }

    // -------------------------------------------------------------------------
    // Password hashing
    // -------------------------------------------------------------------------

    /**
     * Hash a plaintext password using bcrypt.
     *
     * Always use this — never store plaintext or md5/sha1 passwords.
     *
     *   $hash = Auth::hashPassword($request->str('password'));
     *   $store->save(['id' => $id, 'password' => $hash]);
     */
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT);
    }

    /**
     * Verify a plaintext password against a stored hash.
     *
     *   if (!Auth::verifyPassword($input, $user['password'])) {
     *       return $this->apiError(401, 'Invalid credentials.');
     *   }
     */
    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /**
     * Return true if the stored hash should be upgraded (bcrypt cost changed, etc.).
     *
     *   if (Auth::needsRehash($user['password'])) {
     *       $store->save(['id' => $id, 'password' => Auth::hashPassword($plain)]);
     *   }
     */
    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_BCRYPT);
    }

    // -------------------------------------------------------------------------
    // Remember-me (SessionAuth only)
    // -------------------------------------------------------------------------

    /**
     * Log in and set a persistent remember-me cookie.
     *
     * Delegates to SessionAuth::loginWithRemember(). Throws if the active
     * driver does not support remember-me.
     *
     * @param  array         $user   Authenticated user array
     * @param  int           $days   Cookie lifetime (default: 30 days)
     * @param  callable|null $store  fn(string $token, array $user): void — persist the token hash
     * @return string                Raw token (pass to $store to save its hash)
     */
    public static function loginWithRemember(array $user, int $days = 30, ?callable $store = null): string
    {
        $driver = self::driver();
        if (!$driver instanceof Auth\SessionAuth) {
            throw new Auth\AuthException('loginWithRemember() requires SessionAuth driver.');
        }
        return $driver->loginWithRemember($user, $days, $store);
    }

    /**
     * Attempt to resume a session from the remember-me cookie.
     *
     * Call near the start of the request (middleware or indexcommon.php).
     *
     * Pass a $rotateStore callback to enable token rotation on every resume:
     * the old token is replaced with a new one, limiting the damage window if
     * a remember-me cookie is stolen.
     *
     * @param  callable      $userResolver  fn(string $token): array|null
     * @param  callable|null $rotateStore   fn(string $newToken, string $oldToken, array $user): void
     * @param  int           $days          New cookie lifetime when rotating (default: 30)
     */
    public static function resumeFromRemember(
        callable $userResolver,
        ?callable $rotateStore = null,
        int $days = 30
    ): bool {
        $driver = self::driver();
        if (!$driver instanceof Auth\SessionAuth) {
            return false;
        }
        return $driver->resumeFromRemember($userResolver, $rotateStore, $days);
    }

    /**
     * Clear the remember-me cookie. Call alongside logout().
     */
    public static function forgetRemember(): void
    {
        $driver = self::driver();
        if ($driver instanceof Auth\SessionAuth) {
            $driver->forgetRemember();
        }
    }

    // -------------------------------------------------------------------------
    // Password reset
    // -------------------------------------------------------------------------

    /**
     * Generate a password reset token for the given email (cache-backed, 1 hour TTL).
     *
     * Include the returned token in the reset email link.
     *
     *   $token = Auth::createPasswordResetToken($email);
     *   (new Email())->to($email)->subject('Reset your password')
     *       ->html("Click: https://example.com/reset?email={$email}&token={$token}")
     *       ->send();
     *
     * IMPORTANT: rate-limit the endpoint that calls this to prevent inbox flooding.
     *
     *   $limiter = RateLimiter::make('password.reset', 5, 900); // 5 per IP per 15 min
     *   if ($limiter->tooManyAttempts(Request::clientIP())) {
     *       return $this->apiError(429, 'Too many requests. Please try again later.');
     *   }
     *   $limiter->hit(Request::clientIP());
     */
    public static function createPasswordResetToken(string $email, int $ttl = 3600): string
    {
        return Auth\PasswordReset::create($email, $ttl);
    }

    /**
     * Return true if the token is valid and unexpired for the given email.
     */
    public static function verifyPasswordResetToken(string $email, string $token): bool
    {
        return Auth\PasswordReset::verify($email, $token);
    }

    /**
     * Invalidate the reset token after a successful password change.
     */
    public static function invalidatePasswordResetToken(string $email): void
    {
        Auth\PasswordReset::invalidate($email);
    }

    // -------------------------------------------------------------------------
    // Email verification
    // -------------------------------------------------------------------------

    /**
     * Generate an email verification token (cache-backed, 24 hour TTL).
     *
     *   $token = Auth::createVerificationToken($email);
     *   // send verification email with $token in the link
     *
     * IMPORTANT: rate-limit the resend endpoint to prevent inbox flooding.
     *
     *   $limiter = RateLimiter::make('email.verify.resend', 3, 3600); // 3 per IP per hour
     *   if ($limiter->tooManyAttempts(Request::clientIP())) {
     *       return $this->apiError(429, 'Too many requests. Please try again later.');
     *   }
     *   $limiter->hit(Request::clientIP());
     */
    public static function createVerificationToken(string $email, int $ttl = 86400): string
    {
        return Auth\EmailVerification::create($email, $ttl);
    }

    /**
     * Return true if the verification token is valid for the given email.
     */
    public static function verifyEmailToken(string $email, string $token): bool
    {
        return Auth\EmailVerification::verify($email, $token);
    }

    /**
     * Return true if a verification token is currently pending for this email.
     */
    public static function emailVerificationPending(string $email): bool
    {
        return Auth\EmailVerification::isPending($email);
    }

    /**
     * Invalidate the verification token after the email has been confirmed.
     */
    public static function invalidateVerificationToken(string $email): void
    {
        Auth\EmailVerification::invalidate($email);
    }

    // -------------------------------------------------------------------------
    // Two-factor authentication (TOTP — RFC 6238)
    // -------------------------------------------------------------------------

    /**
     * Generate a new TOTP secret for a user.
     *
     * Store the returned string in the user's record (treat it like a password).
     * Show it as a QR code via totpProvisioningUri() during setup.
     */
    public static function generateTotpSecret(): string
    {
        return Auth\Totp::generateSecret();
    }

    /**
     * Verify a 6-digit TOTP code against the user's stored secret.
     *
     *   if (!Auth::verifyTotp($user['totp_secret'], $request->str('code'))) {
     *       return $this->apiError(401, 'Invalid authenticator code.');
     *   }
     */
    public static function verifyTotp(string $secret, string $code, int $window = 1): bool
    {
        return Auth\Totp::verify($secret, $code, $window);
    }

    /**
     * Build the otpauth:// URI for QR code rendering during 2FA setup.
     *
     *   $uri = Auth::totpProvisioningUri($secret, $user['email'], 'MyApp');
     *   // Render $uri as a QR code — user scans it with Google Authenticator etc.
     */
    public static function totpProvisioningUri(string $secret, string $email, string $issuer): string
    {
        return Auth\Totp::provisioningUri($secret, $email, $issuer);
    }

    // -------------------------------------------------------------------------
    // Backup codes (single-use 2FA recovery)
    // -------------------------------------------------------------------------

    /**
     * Generate a set of single-use backup codes.
     *
     * Call when the user enables TOTP. Show the plain codes ONCE, then store
     * only the hashes (via hashBackupCodes()) in the database.
     *
     *   $codes  = Auth::generateBackupCodes();
     *   $hashes = Auth::hashBackupCodes($codes);
     *   // Show $codes to the user; store $hashes in backup_codes table.
     *
     * @param  int      $count Number of codes to generate (default: 10)
     * @return string[]        Plain codes — display to user, never persist
     */
    public static function generateBackupCodes(int $count = 10): array
    {
        return Auth\BackupCodes::generate($count);
    }

    /**
     * Hash an array of plain backup codes for database storage.
     *
     * Input is normalised (lowercase, spaces/hyphens stripped) before hashing
     * so codes work regardless of how the user formatted them.
     *
     * @param  string[] $codes Plain codes from generateBackupCodes()
     * @return string[]        SHA-256 hashes — store these, not the plain codes
     */
    public static function hashBackupCodes(array $codes): array
    {
        return Auth\BackupCodes::hashCodes($codes);
    }

    /**
     * Verify a backup code against the user's unused stored hashes.
     *
     * On success, $matched is set to the consumed hash — mark it as used
     * in the database immediately to prevent reuse.
     *
     *   $unused = (new BackupCodeDataStore())->column('code_hash', ['user_id' => $id, 'used' => 0]);
     *   if (!Auth::verifyBackupCode($input, $unused, $matched)) {
     *       return $this->apiError(401, 'Invalid backup code.');
     *   }
     *   (new BackupCodeDataStore())->save(['code_hash' => $matched, 'used' => 1]);
     *   Auth::login($user->toArray());
     *
     * @param  string   $input        The code the user entered
     * @param  string[] $storedHashes Unused sha-256 hashes from the database
     * @param  string   $matched      Receives the matched hash on success
     * @return bool
     */
    public static function verifyBackupCode(string $input, array $storedHashes, string &$matched = ''): bool
    {
        return Auth\BackupCodes::verify($input, $storedHashes, $matched);
    }
}
