<?php
namespace App\Lib\Production;

/**
 * Cloudflare's edge address ranges, for the trusted proxies (ClientAddress: the word `cloudflare`
 * in SCOURJET_TRUSTED_PROXIES or security.json trusted_proxies stands for all of them) and the
 * nginx allow list of an origin only Cloudflare may reach (deploy/production).
 *
 * Read from the file SCOURJET_CLOUDFLARE_IPS_FILE names (the server's refreshed copy,
 * bin/cloudflare-ips-refresh.php), else the shipped app/Config/cloudflare_ips.json, which holds
 * the ranges as last known when it was written and must be refreshed at setup. A file that is
 * missing or holds no valid range gives none: nothing is trusted, rather than a guess.
 */
final class CloudflareRanges
{
    public const FILE_ENV = 'SCOURJET_CLOUDFLARE_IPS_FILE';
    /** The token that stands for every range in a trusted-proxies list. */
    public const TOKEN = 'cloudflare';

    /** @var array<string, list<string>> path => ranges */
    private static array $cache = [];

    /** @return list<string> every IPv4 and IPv6 range, CIDR */
    public static function all(?string $file = null): array
    {
        $file ??= self::file();
        if (isset(self::$cache[$file])) { return self::$cache[$file]; }
        $j = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $out = [];
        foreach (['ipv4', 'ipv6'] as $k) {
            foreach ((array) ($j[$k] ?? []) as $r) {
                if (is_string($r) && self::valid($r)) { $out[] = $r; }
            }
        }
        return self::$cache[$file] = $out;
    }

    public static function file(): string
    {
        $f = getenv(self::FILE_ENV);
        return is_string($f) && trim($f) !== '' ? trim($f) : dirname(__DIR__, 2) . '/Config/cloudflare_ips.json';
    }

    /** True for an address in one of the ranges. */
    public static function contains(string $ip, ?string $file = null): bool
    {
        foreach (self::all($file) as $r) {
            if (ClientAddress::inRange($ip, $r)) { return true; }
        }
        return false;
    }

    /** A CIDR range: an address, a slash, a prefix length the address family allows. */
    public static function valid(string $range): bool
    {
        if (!preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#', trim($range), $m)) { return false; }
        $bin = @inet_pton($m[1]);
        return $bin !== false && (int) $m[2] <= strlen($bin) * 8;
    }

    /** Forget what was read (tests, a refreshed file). */
    public static function reset(): void
    {
        self::$cache = [];
    }
}
