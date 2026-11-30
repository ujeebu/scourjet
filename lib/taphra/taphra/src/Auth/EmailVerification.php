<?php
namespace Taphra\Auth;


/**
 * Token-based email address verification.
 *
 * Same token model as PasswordReset: cache-backed, hash-only storage.
 *
 * ## Typical flow
 *
 *   // 1. After registration — send a verification email
 *   $token = EmailVerification::create($email, $userId);
 *   // Send: https://example.com/verify-email?token=...&email=...
 *
 *   // 2. User clicks the link
 *   if (!EmailVerification::verify($email, $token)) {
 *       return $this->apiError(422, 'Invalid or expired verification link.');
 *   }
 *   // Mark user as verified in the DB
 *   $store->save(['id' => $userId, 'email_verified_at' => date('Y-m-d H:i:s')]);
 *   EmailVerification::invalidate($email);
 *
 *   // 3. Check verification status anywhere
 *   if (EmailVerification::isPending($email)) { ... }
 *
 * ## Auth facade shortcuts
 *
 *   Auth::createVerificationToken($email, $ttl)
 *   Auth::verifyEmailToken($email, $token)
 *   Auth::invalidateVerificationToken($email)
 */
class EmailVerification
{
    private const CACHE_PREFIX = 'tphr_email_verify_';

    /**
     * Generate a secure random verification token and cache its hash.
     *
     * @param  string $email User's email address to verify
     * @param  int    $ttl   Seconds until the token expires (default: 24 hours)
     * @return string        The plain token — include this in the verification email
     */
    public static function create(string $email, int $ttl = 86400): string
    {
        $token = bin2hex(random_bytes(32));
        Services::cache()->set(self::cacheKey($email), hash('sha256', $token), $ttl);
        return $token;
    }

    /**
     * Return true if the token is valid and has not expired.
     *
     * @param  string $email User's email address
     * @param  string $token The plain token from the verification link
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
     * Return true if a verification token is currently pending for this email.
     *
     * Useful for showing a "Resend verification email" prompt.
     *
     * @param  string $email User's email address
     */
    public static function isPending(string $email): bool
    {
        return Services::cache()->get(self::cacheKey($email)) !== null;
    }

    /**
     * Delete the token after successful verification (prevent reuse).
     *
     * @param  string $email User's email address
     */
    public static function invalidate(string $email): void
    {
        Services::cache()->delete(self::cacheKey($email));
    }

    /**
     * Cache key for an email's verification token. The address is trimmed and
     * lowercased, so case and spaces do not matter, and hashed so it is not
     * stored in plain text in the cache.
     */
    private static function cacheKey(string $email): string
    {
        return self::CACHE_PREFIX . hash('sha256', strtolower(trim($email)));
    }
}
