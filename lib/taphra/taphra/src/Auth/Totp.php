<?php
namespace Taphra\Auth;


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
     * Replay protection: once a counter step is accepted it is recorded in the
     * cache. Any attempt to reuse the same code within the window is rejected,
     * even if presented before the 30-second step expires.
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

        $t        = (int) floor(time() / self::PERIOD);
        $lastUsed = self::getLastUsedCounter($secret);

        for ($i = -$window; $i <= $window; $i++) {
            $counter = $t + $i;
            if ($counter <= $lastUsed) {
                continue; // already consumed — replay attempt
            }
            if (hash_equals(self::generate($secret, $counter), $code)) {
                self::markCounterUsed($secret, $counter);
                return true;
            }
        }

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
     * Return the last accepted time counter for this secret, or -1 if none.
     * Falls back gracefully if the cache is unavailable.
     */
    private static function getLastUsedCounter(string $secret): int
    {
        try {
            $stored = Services::cache()->get(self::replayCacheKey($secret));
            return $stored === null ? -1 : (int) $stored;
        } catch (\Throwable) {
            return -1;
        }
    }

    /**
     * Record the accepted counter in the cache so replays are rejected.
     * TTL covers the full window so the entry expires naturally.
     */
    private static function markCounterUsed(string $secret, int $counter): void
    {
        try {
            // Keep for (window + 1) full periods — enough to outlive any valid window.
            Services::cache()->set(
                self::replayCacheKey($secret),
                $counter,
                self::PERIOD * 4   // 2 minutes at the default 30-second step
            );
        } catch (\Throwable) {
            // Cache unavailable — code was still accepted; skip silently.
        }
    }

    private static function replayCacheKey(string $secret): string
    {
        return '_wa_totp_used_' . hash('sha256', $secret);
    }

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

    private static function base32Decode(string $input): string
    {
        $chars  = self::BASE32_CHARS;
        $input  = strtoupper(preg_replace('/[^A-Z2-7]/', '', $input));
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
