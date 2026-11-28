<?php
namespace App\Lib\Local;

use App\Lib\Account\Edition;
use App\Lib\Production\AppMode;

/**
 * The self-hosted sign-in gate's settings, all from the environment (the installer writes them to .env):
 *
 *  - whether the gate runs (active): never in the hosted edition; always in production and staging; in development only
 *    when SCOURJET_LOCAL_GATE is 1, on, true or yes (dev mode without it is the documented, unsafe developer mode);
 *  - SCOURJET_PORT: the port the browser uses on this machine (loopback names are allowed with it; with none set, with any port);
 *  - SCOURJET_PUBLIC_URL: the https address a reverse proxy serves it on (its host and port are allowed, its origin is the
 *    one writes must come from);
 *  - SCOURJET_ALLOWED_HOSTS: more exact host:port names, comma separated (the container's own health probe, for one);
 *  - SCOURJET_TRUSTED_PROXIES: the exact addresses of the reverse proxies whose X-Forwarded-For and X-Forwarded-Proto count
 *    (no ranges: an entry that is not one address is ignored);
 *  - SCOURJET_APP_KEY: the key that signs the session cookie (32 characters or more); without one, a key made once and
 *    kept in <storage>/meta/app-key (mode 600).
 *
 * Where its state lives: <SCOURJET_STORAGE>/meta (setup.json, sessions.json, maintenance.json, demo.json, app-key), the
 * directory mode 700 and every file 600.
 */
final class LocalConfig
{
    public const LOOPBACK = ['localhost', '127.0.0.1', '[::1]'];

    public static function active(): bool
    {
        if (Edition::isHosted()) { return false; }
        if (AppMode::isProduction()) { return true; }
        return in_array(strtolower(trim((string) getenv('SCOURJET_LOCAL_GATE'))), ['1', 'on', 'true', 'yes'], true);
    }

    public static function storage(): string
    {
        $s = (string) getenv('SCOURJET_STORAGE');
        return rtrim($s !== '' ? $s : dirname(__DIR__, 3) . '/storage/scourjet', '/');
    }

    public static function metaDir(?string $storage = null): string
    {
        return rtrim($storage ?? self::storage(), '/') . '/meta';
    }

    public static function port(): ?int
    {
        $p = trim((string) getenv('SCOURJET_PORT'));
        return ctype_digit($p) && (int) $p >= 1 && (int) $p <= 65535 ? (int) $p : null;
    }

    /** SCOURJET_PUBLIC_URL as scheme://host[:port] (no path, no trailing slash), '' when unset or not an http(s) address. */
    public static function publicUrl(): string
    {
        $u = rtrim(trim((string) getenv('SCOURJET_PUBLIC_URL')), '/');
        return preg_match('#^https?://[^/?\#@\s]+$#i', $u) === 1 ? $u : '';
    }

    /** @return list<string> */
    public static function extraHosts(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) getenv('SCOURJET_ALLOWED_HOSTS'))), static fn(string $h): bool => $h !== ''));
    }

    /** @return list<string> the trusted proxies, exact addresses only */
    public static function trustedProxies(): array
    {
        $out = [];
        foreach (explode(',', (string) getenv('SCOURJET_TRUSTED_PROXIES')) as $v) {
            $v = trim($v);
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP) !== false) { $out[] = $v; }
        }
        return $out;
    }

    /** What HostPolicy checks against. @return array{port: ?int, public: string, extra: list<string>} */
    public static function hosts(): array
    {
        return ['port' => self::port(), 'public' => self::publicUrl(), 'extra' => self::extraHosts()];
    }

    /**
     * The cookie signing key: SCOURJET_APP_KEY when it is 32 characters or more, else the one kept in <meta>/app-key, made
     * on first use (32 random bytes, hex). @throws \RuntimeException when neither can be had (the gate answers 503)
     */
    public static function appKey(?string $metaDir = null): string
    {
        $env = trim((string) getenv('SCOURJET_APP_KEY'));
        if (strlen($env) >= 32) { return $env; }
        $file = ($metaDir ?? self::metaDir()) . '/app-key';
        $have = is_file($file) ? trim((string) @file_get_contents($file)) : '';
        if (strlen($have) >= 32) { return $have; }
        PrivateFile::write($file, bin2hex(random_bytes(32)), true);
        $have = trim((string) @file_get_contents($file));
        if (strlen($have) < 32) { throw new \RuntimeException('No app key: set SCOURJET_APP_KEY, or let ScourJet write <storage>/meta/app-key.'); }
        return $have;
    }
}
