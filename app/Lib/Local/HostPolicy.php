<?php
namespace App\Lib\Local;

/**
 * The gate's Host and Origin rules, as pure functions over the configuration LocalConfig::hosts() gives
 * (['port' => ?int, 'public' => 'scheme://host[:port]' or '', 'extra' => list of host:port]).
 *
 * A Host passes when, normalized (lower case, a name's trailing dot dropped, the scheme's default port when it names none),
 * it is exactly one of: a loopback name (localhost, 127.0.0.1, [::1]) on the configured port (any port when none is
 * configured); the public address's host and port (a Host with no port stands for the public scheme's default); one of
 * the extra names, as written. Never a suffix: x.app.example.com is not app.example.com. Anything that is not a plain
 * host[:port] (spaces, user info, a path) is refused. X-Forwarded-Host is never read.
 *
 * A write's Origin must equal the expected origin (the public one when the Host is the public address, else the request's
 * own scheme and Host); a wrong one is refused even if Sec-Fetch-Site says same-origin. Without an Origin (or with the
 * opaque "null"), only Sec-Fetch-Site: same-origin passes.
 */
final class HostPolicy
{
    /** @return array{0: string, 1: ?int}|null [host, port or null] */
    public static function split(string $authority): ?array
    {
        if (preg_match('/^(\[[0-9a-f:.]+\]|[a-z0-9](?:[a-z0-9.-]*[a-z0-9.])?)(?::(\d{1,5}))?$/i', $authority, $m) !== 1) { return null; }
        $host = strtolower($m[1]);
        if ($host[0] !== '[') { $host = rtrim($host, '.'); }
        if ($host === '' || str_contains($host, '..')) { return null; }
        $port = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) { return null; }
        return [$host, $port];
    }

    public static function defaultPort(string $scheme): int
    {
        return strtolower($scheme) === 'https' ? 443 : 80;
    }

    /** @param array{port: ?int, public: string, extra: list<string>} $cfg */
    public static function hostAllowed(string $host, string $scheme, array $cfg): bool
    {
        $a = self::split($host);
        if ($a === null) { return false; }
        [$name, $port] = $a;
        if (self::isPublic($a, $cfg)) { return true; }
        foreach ($cfg['extra'] as $x) {
            if (self::split($x) === $a) { return true; }
        }
        if (in_array($name, LocalConfig::LOOPBACK, true)) {
            return $cfg['port'] === null || ($port ?? self::defaultPort($scheme)) === $cfg['port'];
        }
        return false;
    }

    /** The origin a write to this Host must come from. @param array{port: ?int, public: string, extra: list<string>} $cfg */
    public static function expectedOrigin(string $host, string $scheme, array $cfg): string
    {
        $a = self::split($host);
        if ($a !== null && self::isPublic($a, $cfg)) { return self::normalizeOrigin($cfg['public']); }
        return self::normalizeOrigin(strtolower($scheme) . '://' . $host);
    }

    public static function originAllowed(?string $origin, ?string $secFetchSite, string $expected): bool
    {
        // "null" is an opaque origin: the browser will not say (a page whose referrer policy is no-referrer sends it on a
        // form post; so does a sandboxed frame). It counts as no Origin: only Sec-Fetch-Site: same-origin passes, and a
        // sandboxed frame on another site says cross-site.
        if ($origin !== null && $origin !== 'null') {
            $n = self::normalizeOrigin($origin);
            return $n !== '' && $expected !== '' && hash_equals($expected, $n);
        }
        return $secFetchSite === 'same-origin';
    }

    /** scheme://host[:port], lower case, the default port left out; '' when $origin is not exactly that. */
    public static function normalizeOrigin(string $origin): string
    {
        if (preg_match('#^(https?)://([^/?\#]+)$#i', $origin, $m) !== 1) { return ''; }
        $scheme = strtolower($m[1]);
        $a = self::split($m[2]);
        if ($a === null) { return ''; }
        [$host, $port] = $a;
        return $scheme . '://' . $host . ($port !== null && $port !== self::defaultPort($scheme) ? ':' . $port : '');
    }

    /** @param array{0: string, 1: ?int} $a @param array{port: ?int, public: string, extra: list<string>} $cfg */
    private static function isPublic(array $a, array $cfg): bool
    {
        if ($cfg['public'] === '' || preg_match('#^(https?)://([^/?\#]+)$#i', $cfg['public'], $m) !== 1) { return false; }
        $p = self::split($m[2]);
        if ($p === null) { return false; }
        $default = self::defaultPort($m[1]);
        return $a[0] === $p[0] && ($a[1] ?? $default) === ($p[1] ?? $default);
    }
}
