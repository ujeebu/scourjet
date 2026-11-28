<?php
namespace App\Lib\Local;

/**
 * The self-hosted session cookie: its claims, signed, in the cookie itself (no PHP session, so no session lock ever holds a
 * live stream). base64url(JSON) . "." . base64url(HMAC-SHA256), under a key derived from the app key. The claims:
 * k (pre: a visitor before sign-in, for the forms' CSRF token; setup: the restricted setup session; admin: signed in),
 * sid (32 or more hex characters: the session's id, which the server keeps for setup and admin), exp (when it ends).
 *
 * The CSRF token of a request is HMAC(key, "csrf|" . sid): bound to its session and never stored.
 */
final class SignedCookie
{
    public const KINDS = ['pre', 'setup', 'admin'];
    private const MAX = 4000;

    private string $key;

    public function __construct(string $appKey)
    {
        if (strlen($appKey) < 32) { throw new \InvalidArgumentException('The app key is shorter than 32 characters.'); }
        $this->key = hash_hmac('sha256', 'scourjet-local-session-v1', $appKey, true);
    }

    /** @param array<string,mixed> $claims */
    public function seal(array $claims): string
    {
        $body = self::b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        return $body . '.' . self::b64(hash_hmac('sha256', $body, $this->key, true));
    }

    /** The claims, or null when the value is not one this key signed, or has expired at $now. @return array<string,mixed>|null */
    public function open(string $value, int $now): ?array
    {
        if ($value === '' || strlen($value) > self::MAX || preg_match('/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $value, $m) !== 1) { return null; }
        if (!hash_equals(self::b64(hash_hmac('sha256', $m[1], $this->key, true)), $m[2])) { return null; }
        $c = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
        if (!is_array($c) || !in_array($c['k'] ?? null, self::KINDS, true) || !is_string($c['sid'] ?? null)
            || preg_match('/^[a-f0-9]{32,128}$/', $c['sid']) !== 1 || !is_int($c['exp'] ?? null) || $c['exp'] <= $now) {
            return null;
        }
        return $c;
    }

    public function csrf(string $sid): string
    {
        return hash_hmac('sha256', 'csrf|' . $sid, $this->key);
    }

    public function csrfOk(string $sid, string $token): bool
    {
        return $token !== '' && hash_equals($this->csrf($sid), $token);
    }

    public static function newSid(): string
    {
        return bin2hex(random_bytes(16));
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
