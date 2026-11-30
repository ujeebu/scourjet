<?php
namespace Taphra\Auth;

/**
 * Minimal HS256 JSON Web Token implementation.
 *
 * No external dependencies — uses only PHP's built-in hash_hmac and
 * base64 functions. Needs PHP 8.2 or later, like the rest of the framework.
 *
 * --- Encoding ---
 *
 *   $token = Jwt::encode(['sub' => $userId, 'role' => 'admin'], $secret);
 *   // Optional: custom TTL in seconds (default 3600)
 *   $token = Jwt::encode(['sub' => $userId], $secret, 7200);
 *
 * --- Decoding ---
 *
 *   try {
 *       $payload = Jwt::decode($token, $secret);
 *       $userId  = $payload['sub'];
 *   } catch (\RuntimeException $e) {
 *       // Invalid signature, expired, or malformed
 *   }
 *
 * --- Checking expiry without throwing ---
 *
 *   if (Jwt::isExpired($token, $secret)) { ... }
 *
 * --- Access and refresh tokens ---
 *
 * Mark what a token is for in its `token_use` claim when you issue it:
 *
 *   $access  = Jwt::encode(['sub' => $id, 'token_use' => Jwt::ACCESS], $secret, 900);
 *   $refresh = Jwt::encode(['sub' => $id, 'token_use' => Jwt::REFRESH], $secret, 604800);
 *
 * JwtMiddleware and JwtAuth accept access tokens only (isAccessToken()); a
 * refresh endpoint accepts refresh tokens only (isRefreshToken()).
 */
class Jwt
{
    /** The claim that says what a token is for. */
    public const USE_CLAIM = 'token_use';

    /** token_use of a token that authenticates requests. */
    public const ACCESS = 'access';

    /** token_use of a token that is only good for getting a new access token. */
    public const REFRESH = 'refresh';

    /**
     * Claims that other code uses to mark a refresh token; a token one of
     * them marks is never an access token. `_type` is what make:auth
     * controllers wrote before token_use.
     */
    private const OTHER_USE_CLAIMS = ['_type', 'typ', 'type'];

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Encode a payload into a signed JWT string.
     *
     * Automatically adds `iat` (issued-at) and `exp` (expiry) claims unless
     * they are already present in $payload. Pass $ttl = 0 to omit `exp`.
     *
     * @param  array  $payload  Claims to include in the token
     * @param  string $secret   HMAC signing secret
     * @param  int    $ttl      Lifetime in seconds (default 3600; 0 = no expiry)
     * @return string           Compact JWT (header.payload.signature)
     * @throws \InvalidArgumentException  Secret shorter than 32 bytes
     */
    public static function encode(array $payload, string $secret, int $ttl = 3600): string
    {
        self::assertSecret($secret);
        if (!isset($payload['iat'])) {
            $payload['iat'] = time();
        }
        if ($ttl > 0 && !isset($payload['exp'])) {
            $payload['exp'] = $payload['iat'] + $ttl;
        }

        $header  = self::b64e(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
        $body    = self::b64e(json_encode($payload));
        $sig     = self::sign("{$header}.{$body}", $secret);

        return "{$header}.{$body}.{$sig}";
    }

    /**
     * Decode and verify a JWT, returning the payload array.
     *
     * @param  string $token   Compact JWT string
     * @param  string $secret  HMAC signing secret
     * @return array           Decoded payload
     * @throws \InvalidArgumentException  Token is malformed (wrong number of segments) or secret shorter than 32 bytes
     * @throws \RuntimeException          Signature invalid, token expired, or its nbf (not before) time not reached
     */
    public static function decode(string $token, string $secret): array
    {
        self::assertSecret($secret);
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('JWT must have three dot-separated segments.');
        }

        [$headerB64, $bodyB64, $sigB64] = $parts;

        // Constant-time signature check
        $expected = self::sign("{$headerB64}.{$bodyB64}", $secret);
        if (!hash_equals($expected, $sigB64)) {
            throw new \RuntimeException('JWT signature verification failed.');
        }

        $payload = json_decode(self::b64d($bodyB64), true);
        if (!is_array($payload)) {
            throw new \RuntimeException('JWT payload is not a valid JSON object.');
        }

        if (isset($payload['exp']) && $payload['exp'] < time()) {
            throw new \RuntimeException('JWT has expired.');
        }
        // RFC 7519 4.1.5: a token must not be accepted before its "not before" time.
        if (isset($payload['nbf']) && $payload['nbf'] > time()) {
            throw new \RuntimeException('JWT is not valid yet.');
        }

        return $payload;
    }

    /**
     * Return true if the token is expired (or if the signature is invalid).
     * Does NOT throw; returns true on any decode failure.
     *
     * @param  string $token
     * @param  string $secret
     * @return bool
     */
    public static function isExpired(string $token, string $secret): bool
    {
        try {
            self::decode($token, $secret);
            return false;
        } catch (\Exception $e) {
            return true;
        }
    }

    /**
     * Whether verified claims are those of an access token: token_use is
     * "access" or absent (a token issued without it), and no `_type`, `typ`
     * or `type` claim marks it as a refresh token. Any other token_use
     * (refresh, id, ...) is not an access token.
     *
     * @param array<string, mixed> $claims
     */
    public static function isAccessToken(array $claims): bool
    {
        if (array_key_exists(self::USE_CLAIM, $claims) && $claims[self::USE_CLAIM] !== self::ACCESS) {
            return false;
        }
        foreach (self::OTHER_USE_CLAIMS as $claim) {
            if (isset($claims[$claim]) && is_string($claims[$claim])
                && stripos($claims[$claim], self::REFRESH) !== false) {
                return false;
            }
        }
        return true;
    }

    /**
     * Whether verified claims are those of a refresh token: token_use is
     * "refresh", or the token has no token_use and its `_type` is "refresh"
     * (refresh tokens from make:auth controllers written before token_use).
     *
     * @param array<string, mixed> $claims
     */
    public static function isRefreshToken(array $claims): bool
    {
        if (array_key_exists(self::USE_CLAIM, $claims)) {
            return $claims[self::USE_CLAIM] === self::REFRESH;
        }
        return ($claims['_type'] ?? null) === self::REFRESH;
    }

    /**
     * Decode the payload WITHOUT verifying the signature.
     * Useful for reading claims from an already-validated token (e.g. after
     * JwtMiddleware has verified it), or for inspecting tokens in debug tools.
     *
     * Never use this to make authorization decisions.
     *
     * @param  string $token
     * @return array
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    public static function unsafeDecode(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new \InvalidArgumentException('JWT must have three dot-separated segments.');
        }

        $payload = json_decode(self::b64d($parts[1]), true);
        if (!is_array($payload)) {
            throw new \RuntimeException('JWT payload is not a valid JSON object.');
        }

        return $payload;
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /** Minimum HS256 secret length in bytes (RFC 7518 section 3.2: at least the hash size). */
    public const MIN_SECRET_BYTES = 32;

    /**
     * Refuse an empty or short HMAC secret: a short secret lets anyone who
     * can guess or brute-force it forge tokens. Generate one with
     * `bin2hex(random_bytes(32))` (or `php taphra key:generate`).
     *
     * @throws \InvalidArgumentException
     */
    public static function assertSecret(string $secret): void
    {
        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new \InvalidArgumentException(
                'JWT secret must be at least ' . self::MIN_SECRET_BYTES . ' bytes long; got ' . strlen($secret) . '.'
            );
        }
    }

    /**
     * HMAC-SHA256 signature, base64url-encoded.
     */
    private static function sign(string $data, string $secret): string
    {
        return self::b64e(hash_hmac('sha256', $data, $secret, true));
    }

    /** Base64url encode (RFC 4648 §5, no padding). */
    private static function b64e(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /** Base64url decode. */
    private static function b64d(string $data): string
    {
        $rem     = strlen($data) % 4;
        $padded  = $rem ? $data . str_repeat('=', 4 - $rem) : $data;
        return base64_decode(strtr($padded, '-_', '+/'));
    }
}
