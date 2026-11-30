<?php
namespace Taphra\Auth;

/**
 * Cache-backed JWT revocation list.
 *
 * Tokens are stateless by design, but you may need to invalidate them before
 * they expire — e.g. on logout, password change, or account suspension.
 * Revocation works by recording the token's `jti` claim in the cache until
 * the token's natural expiry, then letting it fall off automatically.
 *
 * JwtAuth::resolve() checks the revocation list on every request automatically.
 * You do not need to call isRevoked() manually.
 *
 * ## Usage
 *
 *   // On logout (or password change, account suspension, etc.)
 *   $jti = Auth::user('jti');
 *   $exp = Auth::user('exp');   // the token's expiry timestamp
 *   Auth::revokeToken($jti, $exp - time());
 *
 * ## Auth facade shortcuts
 *
 *   Auth::revokeToken(string $jti, int $ttl): void    — blacklist this token
 *   Auth::isTokenRevoked(string $jti): bool           — check (called automatically by JwtAuth)
 */
class JwtRevocation
{
    private const CACHE_PREFIX = 'tphr_jwt_revoked_';

    /**
     * Add a token's jti to the revocation list.
     *
     * Set $ttl to the token's remaining lifetime so the cache entry expires
     * naturally when the token itself would have expired anyway.
     *
     *   $ttl = max(0, (int) Auth::user('exp') - time());
     *   Auth::revokeToken(Auth::user('jti'), $ttl);
     *
     * @param string $jti The `jti` claim value from the token payload.
     * @param int    $ttl Seconds until the cache entry expires.
     */
    public static function revoke(string $jti, int $ttl): void
    {
        if ($ttl <= 0) {
            return; // token already expired — nothing to revoke
        }
        Services::cache()->set(self::CACHE_PREFIX . $jti, 1, $ttl);
    }

    /**
     * Return true if the given jti has been revoked.
     *
     * Called automatically by JwtAuth::resolve() — you only need this for
     * out-of-band checks (e.g. a middleware that runs before auth).
     *
     * @param string $jti
     */
    public static function isRevoked(string $jti): bool
    {
        try {
            return Services::cache()->has(self::CACHE_PREFIX . $jti);
        } catch (\Throwable) {
            // Cache unavailable — fail open to prevent mass logouts during outages.
            // Tradeoff: revoked tokens may be briefly valid while the cache is down.
            return false;
        }
    }
}
