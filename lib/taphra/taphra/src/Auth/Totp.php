<?php
namespace Taphra\Auth;

use Taphra\Cache\AddIfAbsentInterface;
use Taphra\Cache\CompareAndDeleteInterface;

/**
 * TOTP (Time-based One-Time Password) — RFC 6238.
 *
 * Pure PHP implementation — no external dependencies.
 * Compatible with Google Authenticator, Authy, 1Password, Bitwarden, etc.
 *
 * ## Usage
 *
 *   // 1. Generate and store a secret per user (store in DB, not in session)
 *   $secret = Totp::generateSecret();
 *
 *   // 2. Show the provisioning URI as a QR code so the user can scan it
 *   $uri = Totp::provisioningUri($secret, 'alice@example.com', 'MyApp');
 *   // Render $uri as a QR code with any QR library or Google Charts API
 *
 *   // 3. Verify the code the user types in
 *   if (Totp::verify($secret, $userCode)) {
 *       Auth::login($user);
 *   }
 *
 * ## Auth facade shortcuts
 *
 *   Auth::generateTotpSecret()
 *   Auth::verifyTotp($secret, $code)
 *   Auth::totpProvisioningUri($secret, $email, $issuer)
 */
class Totp
{
    private const DIGITS  = 6;
    private const PERIOD  = 30;
    private const ALGO    = 'sha1';

    // Base32 alphabet (RFC 4648)
    private const BASE32_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Seconds a verification lock lives at most, so one left by a crashed request frees itself. */
    private const LOCK_TTL = 5;

    /** @var \Taphra\AttemptLimiterInterface|null Optional limit on failed codes per secret. */
    private static ?\Taphra\AttemptLimiterInterface $limiter = null;

    /**
     * Limit failed verifications per secret (per account), for example
     * 5 wrong codes per 5 minutes:
     *
     *   Totp::setAttemptLimiter(RateLimiter::make('totp', 5, 300));
     *
     * While the limit is reached verify() returns false without checking the
     * code. Each wrong code counts as one attempt; a correct code clears the
     * count. Pass null to remove the limiter. Also limit login attempts per
     * IP and account in the app: this hook only covers the code check.
     */
    public static function setAttemptLimiter(?\Taphra\AttemptLimiterInterface $limiter): void
    {
        self::$limiter = $limiter;
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Generate a new random TOTP secret (Base32-encoded, 160 bits).
     *
     * Store this in the user's record. Never expose it after setup.
     * Encrypt at rest — a leaked secret allows offline TOTP forgery:
     *
     *   $secret    = Totp::generateSecret();
     *   $encrypted = \Taphra\Crypt::encrypt($secret, config('app.key'));
     *   // store $encrypted; decrypt before calling verify() or provisioningUri()
     */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    /**
     * Verify a 6-digit TOTP code against a secret.
     *
     * $window controls clock-skew tolerance: 1 means accept the previous and
     * next 30-second window in addition to the current one. Keep it at 1.
     *
     * Replay protection: an accepted code is claimed in the cache, so it is
     * accepted once, even when two requests send it at the same moment, and
     * no older code is accepted after a newer one. The verifications of one
     * secret run one at a time, under a short lock in the cache: one that
     * starts while another is running is refused, so the last accepted step
     * only moves forward. The lock and the claim are atomic when the cache
     * implements Taphra\Cache\AddIfAbsentInterface (the framework's cachers
     * and the adapter Auth uses by default do). With a PSR-16 cache given to
     * Auth::setCacheDriver() that does not, both fall back to get() then
     * set(), and two requests at the same moment can both pass. The check
     * fails closed: when the cache cannot be read or written, verify()
     * returns false.
     *
     * @param  string $secret  Base32-encoded secret from generateSecret()
     * @param  string $code    6-digit string from the authenticator app
     * @param  int    $window  Number of time steps to check either side of now
     */
    public static function verify(string $secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code); // strip spaces
        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $limitKey = 'totp_' . hash('sha256', $secret);
        if (self::$limiter !== null && self::$limiter->tooManyAttempts($limitKey)) {
            return false;
        }

        $lock = self::lockSecret($secret);
        if ($lock === null) {
            return false; // another verification of this secret is running, or the cache failed
        }
        try {
            return self::verifyLocked($secret, $code, $window, $limitKey);
        } finally {
            self::unlockSecret($secret, $lock);
        }
    }

    /**
     * The check itself, run under the secret's verification lock: find the
     * step the code belongs to, refuse a step at or before the last accepted
     * one, then claim the step and record it as the last accepted.
     */
    private static function verifyLocked(string $secret, string $code, int $window, string $limitKey): bool
    {
        $t        = (int) floor(time() / self::PERIOD);
        $lastUsed = self::getLastUsedCounter($secret);
        if ($lastUsed === null) {
            return false; // cache unavailable: cannot rule out a replay
        }

        for ($i = -$window; $i <= $window; $i++) {
            $counter = $t + $i;
            if ($counter <= $lastUsed) {
                continue; // already consumed — replay attempt
            }
            if (hash_equals(self::generate($secret, $counter), $code)) {
                // Claimed already (a parallel replay), or not recorded: fail closed.
                if (!self::claimCounter($secret, $counter, $window) || !self::markCounterUsed($secret, $counter, $window)) {
                    return false;
                }
                self::$limiter?->clear($limitKey);
                return true;
            }
        }

        self::$limiter?->hit($limitKey);
        return false;
    }

    /**
     * Build the otpauth:// URI for QR code generation.
     *
     * Render the returned string as a QR code — the user scans it with their
     * authenticator app to add the account.
     *
     * @param  string $secret  Base32-encoded secret
     * @param  string $email   User's email or username (shown in the app)
     * @param  string $issuer  App name (shown in the app)
     */
    public static function provisioningUri(string $secret, string $email, string $issuer): string
    {
        $label = rawurlencode($issuer . ':' . $email);
        return 'otpauth://totp/' . $label
            . '?secret=' . $secret
            . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1'
            . '&digits=' . self::DIGITS
            . '&period=' . self::PERIOD;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Generate the TOTP code for a given time counter.
     *
     * @internal Used by verify(); exposed for testing.
     */
    public static function generate(string $secret, ?int $counter = null): string
    {
        $counter ??= (int) floor(time() / self::PERIOD);
        $key      = self::base32Decode($secret);
        $msg      = pack('J', $counter); // 64-bit big-endian unsigned

        $hash   = hash_hmac(self::ALGO, $msg, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;

        $otp = ((ord($hash[$offset])     & 0x7F) << 24)
             | ((ord($hash[$offset + 1]) & 0xFF) << 16)
             | ((ord($hash[$offset + 2]) & 0xFF) << 8)
             |  (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($otp % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    // -------------------------------------------------------------------------
    // Replay protection helpers
    // -------------------------------------------------------------------------

    /**
     * Return the last accepted time counter for this secret, -1 if none, or
     * null when the cache is unavailable (the caller then rejects the code).
     */
    private static function getLastUsedCounter(string $secret): ?int
    {
        try {
            $stored = Services::cache()->get(self::replayCacheKey($secret));
            return $stored === null ? -1 : (int) $stored;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Claim an accepted counter, so two requests with the same code cannot
     * both pass: add() on a cache that implements AddIfAbsentInterface (one
     * atomic step), otherwise get() then set(), which is not atomic. False
     * when the code was claimed already or the cache failed.
     */
    private static function claimCounter(string $secret, int $counter, int $window): bool
    {
        $key = self::replayCacheKey($secret) . '_' . $counter;
        try {
            $cache = Services::cache();
            if ($cache instanceof AddIfAbsentInterface) {
                return $cache->add($key, $counter, self::replayTtl($window));
            }
            return $cache->get($key) === null && $cache->set($key, $counter, self::replayTtl($window)) !== false;
        } catch (\Throwable) {
            return false; // cache unavailable: fail closed
        }
    }

    /**
     * Record the last accepted counter, so no older code of the window is
     * accepted after it.
     */
    private static function markCounterUsed(string $secret, int $counter, int $window): bool
    {
        try {
            return Services::cache()->set(self::replayCacheKey($secret), $counter, self::replayTtl($window)) !== false;
        } catch (\Throwable) {
            return false; // cache unavailable: fail closed
        }
    }

    /**
     * Seconds a claim must last: a code is accepted during the 2 * $window + 1
     * steps around its own, so one step more outlives them all (two minutes
     * at the default window of 1).
     */
    private static function replayTtl(int $window): int
    {
        return self::PERIOD * (2 * max(0, $window) + 2);
    }

    /**
     * Take the secret's verification lock: a random token added under its
     * lock key for LOCK_TTL seconds (add() where the cache implements
     * AddIfAbsentInterface, otherwise get() then set(), which is not
     * atomic). Null when another verification holds it or the cache failed.
     */
    private static function lockSecret(string $secret): ?string
    {
        $token = bin2hex(random_bytes(8));
        $key   = self::replayCacheKey($secret) . '_lock';
        try {
            $cache = Services::cache();
            $taken = $cache instanceof AddIfAbsentInterface
                ? $cache->add($key, $token, self::LOCK_TTL)
                : ($cache->get($key) === null && $cache->set($key, $token, self::LOCK_TTL) !== false);
            return $taken ? $token : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Release the verification lock while it is still this call's token:
     * deleteIfEquals() where the cache implements CompareAndDeleteInterface,
     * else (or when that kept it, as a custom cacher's default does) a get()
     * then delete(). A lock that is not released expires after LOCK_TTL.
     */
    private static function unlockSecret(string $secret, string $token): void
    {
        $key = self::replayCacheKey($secret) . '_lock';
        try {
            $cache = Services::cache();
            if ($cache instanceof CompareAndDeleteInterface && $cache->deleteIfEquals($key, $token)) {
                return;
            }
            if ($cache->get($key) === $token) {
                $cache->delete($key);
            }
        } catch (\Throwable) {
            // The lock expires on its own.
        }
    }

    /** Cache key of the last accepted counter for a secret (hashed, so the secret never reaches the cache). */
    private static function replayCacheKey(string $secret): string
    {
        return 'tphr_totp_used_' . hash('sha256', $secret);
    }

    /** RFC 4648 base32 encoding without '=' padding, as authenticator apps expect. */
    private static function base32Encode(string $bytes): string
    {
        $chars  = self::BASE32_CHARS;
        $result = '';
        $bits   = 0;
        $buf    = 0;

        foreach (str_split($bytes) as $byte) {
            $buf  = ($buf << 8) | ord($byte);
            $bits += 8;
            while ($bits >= 5) {
                $bits   -= 5;
                $result .= $chars[($buf >> $bits) & 0x1F];
            }
        }

        if ($bits > 0) {
            $result .= $chars[($buf << (5 - $bits)) & 0x1F];
        }

        return $result;
    }

    /**
     * Decode a base32 secret to raw bytes, in any letter case. Only the
     * RFC 4648 alphabet (A-Z, 2-7) is read; anything else, padding and spaces
     * included, is skipped.
     */
    private static function base32Decode(string $input): string
    {
        $chars  = self::BASE32_CHARS;
        $input  = (string) preg_replace('/[^A-Z2-7]/', '', strtoupper($input));
        $result = '';
        $bits   = 0;
        $buf    = 0;

        foreach (str_split($input) as $char) {
            $pos = strpos($chars, $char);
            if ($pos === false) {
                continue;
            }
            $buf  = ($buf << 5) | $pos;
            $bits += 5;
            if ($bits >= 8) {
                $bits   -= 8;
                $result .= chr(($buf >> $bits) & 0xFF);
            }
        }

        return $result;
    }
}
