<?php
namespace App\Lib\Local;

/**
 * The self-hosted session of the request LocalGate is answering, for the actions and the views: its kind (pre, setup or
 * admin), its id, its CSRF token (the layouts' meta tag and the forms' _csrf field). An action asks for a new cookie with
 * issue() (sign-in, the setup token, a password change: always a new id) or for the cookie's end with end(); the gate
 * writes it once the action returns. Empty outside LocalGate (dev mode without the gate, the hosted edition).
 */
final class LocalSession
{
    /** @var array<string,mixed>|null */
    private static ?array $claims = null;
    private static string $csrf = '';
    /** @var array{k: string, sid: string, exp: int}|null */
    private static ?array $issue = null;
    private static bool $end = false;
    private static ?SignedCookie $signer = null;
    private static string $client = '';

    /** @param array<string,mixed>|null $claims */
    public static function begin(?array $claims, SignedCookie $signer, string $client): void
    {
        self::$claims = $claims;
        self::$signer = $signer;
        self::$csrf = $claims !== null ? $signer->csrf((string) $claims['sid']) : '';
        self::$issue = null;
        self::$end = false;
        self::$client = $client;
    }

    public static function clear(): void
    {
        self::$claims = null;
        self::$signer = null;
        self::$csrf = '';
        self::$issue = null;
        self::$end = false;
        self::$client = '';
    }

    /** True while LocalGate answers this request. */
    public static function active(): bool { return self::$signer !== null; }

    public static function kind(): ?string { return self::$claims['k'] ?? null; }

    public static function sid(): ?string { return isset(self::$claims['sid']) ? (string) self::$claims['sid'] : null; }

    public static function signedIn(): bool { return self::kind() === 'admin'; }

    public static function inSetup(): bool { return self::kind() === 'setup'; }

    /** The CSRF token for this request's forms ('' outside the gate). */
    public static function csrf(): string { return self::$csrf; }

    /** The client's address as the gate counts it (trusted proxies only). */
    public static function client(): string { return self::$client; }

    /** A new session cookie of $kind for $sid until $expires; the page this action renders already uses its CSRF token. */
    public static function issue(string $kind, string $sid, int $expires): void
    {
        self::$issue = ['k' => $kind, 'sid' => $sid, 'exp' => $expires];
        self::$end = false;
        self::$claims = self::$issue;
        self::$csrf = self::$signer?->csrf($sid) ?? '';
    }

    public static function end(): void
    {
        self::$end = true;
        self::$issue = null;
    }

    /** @return array{k: string, sid: string, exp: int}|null */
    public static function pending(): ?array { return self::$issue; }

    public static function ending(): bool { return self::$end; }
}
