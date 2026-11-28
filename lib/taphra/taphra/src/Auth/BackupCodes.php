<?php
namespace Taphra\Auth;

/**
 * Single-use backup codes for 2FA account recovery.
 *
 * Generate a set of codes when the user enables TOTP; show them once and store
 * only their hashes. When a user loses their authenticator they can consume one
 * code to regain access. Each code is invalidated on use.
 *
 * ## Typical flow
 *
 *   // 1. When enabling 2FA — generate codes and show them to the user ONCE
 *   $codes  = BackupCodes::generate();           // 10 plain codes
 *   $hashes = BackupCodes::hashCodes($codes);    // store these in the DB
 *   // Show $codes to the user; never store or log the plain values.
 *
 *   // 2. User enters a backup code at the 2FA prompt
 *   $unused = (new BackupCodeDataStore())->column('code_hash', ['user_id' => $id, 'used' => 0]);
 *   if (!BackupCodes::verify($input, $unused, $matched)) {
 *       return $this->apiError(401, 'Invalid backup code.');
 *   }
 *   // Consume the matched hash so it cannot be reused
 *   (new BackupCodeDataStore())->save(['code_hash' => $matched, 'used' => 1]);
 *   Auth::login($user->toArray());
 *
 * ## Auth facade shortcuts
 *
 *   $codes  = Auth::generateBackupCodes();                       // array of plain codes
 *   $hashes = Auth::hashBackupCodes($codes);                     // array of sha256 hashes
 *   $ok     = Auth::verifyBackupCode($input, $hashes, $matched); // bool; $matched = used hash
 */
class BackupCodes
{
    /** Default number of codes to generate */
    private const DEFAULT_COUNT = 10;

    /** Characters per code — 10 gives ~51 bits of entropy with this alphabet */
    private const LENGTH = 10;

    /**
     * Alphabet: lowercase alphanumeric without visually ambiguous characters
     * (0/O, 1/I/l) so codes can be read aloud and typed without errors.
     */
    private const ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Generate a fresh set of backup codes.
     *
     * Store only the hashes (via hashCodes()) — never persist the plain values.
     *
     * IMPORTANT: rate-limit the endpoint that triggers code generation/regeneration
     * to prevent enumeration attacks:
     *
     *   $limiter = RateLimiter::make('2fa.backup.generate', 5, 3600); // 5 per IP per hour
     *   if ($limiter->tooManyAttempts(Request::clientIP())) {
     *       return $this->apiError(429, 'Too many requests.');
     *   }
     *   $limiter->hit(Request::clientIP());
     *
     * Also rate-limit the verification endpoint — backup codes are high-value targets:
     *
     *   $limiter = RateLimiter::make('2fa.backup.verify', 10, 900); // 10 per IP per 15 min
     *
     * @param  int      $count Number of codes (default: 10)
     * @return string[]        Plain codes, ready to display to the user
     */
    public static function generate(int $count = self::DEFAULT_COUNT): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = self::randomCode();
        }
        return $codes;
    }

    /**
     * Hash an array of plain codes for database storage.
     *
     * Input is normalised (lowercase, spaces and hyphens stripped) before hashing,
     * so codes presented in any common formatting will match.
     *
     * @param  string[] $codes Plain codes from generate()
     * @return string[]        SHA-256 hashes in the same order
     */
    public static function hashCodes(array $codes): array
    {
        return array_map([self::class, 'hashOne'], $codes);
    }

    /**
     * Verify a backup code against a list of unused stored hashes.
     *
     * Uses hash_equals() on every hash to prevent timing side-channels.
     * On success, $matched is set to the consumed hash so the caller can
     * mark it as used in the database (preventing reuse).
     *
     * Returns false immediately when $storedHashes is empty (all codes used up).
     *
     * @param  string   $input        The code the user typed
     * @param  string[] $storedHashes Array of unused sha-256 hashes from the DB
     * @param  string   $matched      Receives the matched hash on success
     * @return bool
     */
    public static function verify(string $input, array $storedHashes, string &$matched = ''): bool
    {
        if (empty($storedHashes)) {
            return false;
        }

        $hash = self::hashOne($input);

        foreach ($storedHashes as $stored) {
            if (hash_equals($stored, $hash)) {
                $matched = $stored;
                return true;
            }
        }

        return false;
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    private static function hashOne(string $code): string
    {
        $normalised = strtolower(preg_replace('/[\s\-]/', '', $code));
        return hash('sha256', $normalised);
    }

    /**
     * Generate one backup code using rejection sampling to avoid modulo bias.
     */
    private static function randomCode(): string
    {
        $alphabet = self::ALPHABET;
        $len      = strlen($alphabet);
        $code     = '';

        // Over-generate raw bytes; rejection sampling keeps distribution uniform.
        $bytes = random_bytes(self::LENGTH * 3);
        $pos   = 0;

        while (strlen($code) < self::LENGTH) {
            if ($pos >= strlen($bytes)) {
                $bytes = random_bytes(self::LENGTH * 3);
                $pos   = 0;
            }
            $byte = ord($bytes[$pos++]);
            // Reject bytes that would introduce modulo bias
            if ($byte < 256 - (256 % $len)) {
                $code .= $alphabet[$byte % $len];
            }
        }

        return $code;
    }
}
