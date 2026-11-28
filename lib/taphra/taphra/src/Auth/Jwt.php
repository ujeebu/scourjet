<?php
namespace Taphra\Auth;

/**
 * Minimal HS256 JSON Web Token implementation.
 *
 * No external dependencies — uses only PHP's built-in hash_hmac and
 * base64 functions. Compatible with PHP 7.4+.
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
 */
class Jwt
{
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
     */
    public static function encode(array $payload, string $secret, int $ttl = 3600): string
    {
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
     * @throws \InvalidArgumentException  Token is malformed (wrong number of segments)
     * @throws \RuntimeException          Signature invalid or token has expired
     */
    public static function decode(string $token, string $secret): array
    {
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
