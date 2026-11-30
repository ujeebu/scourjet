<?php
namespace Taphra\Auth;


/**
 * Token-based password reset.
 *
 * Tokens are stored in the application cache (no extra DB table required).
 * The token itself is never stored — only its SHA-256 hash — so a cache
 * dump cannot be used to reset passwords.
 *
 * ## Typical flow
 *
 *   // 1. User submits "forgot password" form with their email
 *   $token = PasswordReset::create($email);
 *   // Send $token in an email: https://example.com/reset?token=...&email=...
 *
 *   // 2. User clicks the link — verify before showing the reset form
 *   if (!PasswordReset::verify($email, $token)) {
 *       return $this->apiError(422, 'Invalid or expired reset link.');
 *   }
 *
 *   // 3. User submits new password — update DB, then invalidate the token
 *   $store->save(['id' => $userId, 'password' => Auth::hashPassword($newPwd)]);
 *   PasswordReset::invalidate($email);
 *
 * ## Auth facade shortcuts
 *
 *   Auth::createPasswordResetToken($email, $ttl)
 *   Auth::verifyPasswordResetToken($email, $token)
 *   Auth::invalidatePasswordResetToken($email)
 */
class PasswordReset
{
    private const CACHE_PREFIX = 'tphr_pwd_reset_';

    /**
     * Generate a secure random token for the given email and cache its hash.
     *
     * @param  string $email User's email address
     * @param  int    $ttl   Seconds until the token expires (default: 1 hour)
     * @return string        The plain token — include this in the reset email
     */
    public static function create(string $email, int $ttl = 3600): string
    {
        $token = bin2hex(random_bytes(32));
        Services::cache()->set(self::cacheKey($email), hash('sha256', $token), $ttl);
        return $token;
    }

    /**
     * Return true if the token is valid and has not expired.
     *
     * Uses hash_equals() to prevent timing attacks.
     *
     * @param  string $email User's email address
     * @param  string $token The plain token from the reset link
     */
    public static function verify(string $email, string $token): bool
    {
        $stored = Services::cache()->get(self::cacheKey($email));
        if ($stored === null) {
            return false;
        }
        return hash_equals($stored, hash('sha256', $token));
    }

    /**
     * Delete the token, preventing reuse after a successful reset.
     *
     * @param  string $email User's email address
     */
    public static function invalidate(string $email): void
    {
        Services::cache()->delete(self::cacheKey($email));
    }

    /**
     * Cache key for an email's reset token. The address is trimmed and
     * lowercased, so case and spaces do not matter, and hashed so it is not
     * stored in plain text in the cache.
     */
    private static function cacheKey(string $email): string
    {
        return self::CACHE_PREFIX . hash('sha256', strtolower(trim($email)));
    }
}
