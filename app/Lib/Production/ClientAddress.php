<?php
namespace App\Lib\Production;

/**
 * The client of a request as the app should count it (rate limits, sign-up's address for Ujeebu):
 * REMOTE_ADDR, unless REMOTE_ADDR is a reverse proxy the operator trusts (security.json
 * trusted_proxies, or SCOURJET_TRUSTED_PROXIES); then the nearest address in X-Forwarded-For that
 * is not one of those proxies. A forwarded header from anyone else is ignored, so a client can't
 * pick its own address and escape a limit. Behind an untrusted proxy every visitor shares one
 * address (and one limit): set the proxy's address.
 *
 * Behind Cloudflare: the word `cloudflare` in the list stands for Cloudflare's ranges
 * (CloudflareRanges), and a request from one of them names its visitor in CF-Connecting-IP,
 * which is believed only then (from a trusted proxy that is Cloudflare's), before X-Forwarded-For.
 */
final class ClientAddress
{
    /** @param array<string,mixed>|null $server default $_SERVER */
    public static function of(?array $server = null): string
    {
        $server ??= $_SERVER;
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        if ($remote === '' || !self::trusted($remote)) { return $remote; }   // '' when there is none (the CLI)
        $cf = trim((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
        if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP) !== false && CloudflareRanges::contains($remote)) {
            return $cf;
        }
        $hops = array_reverse(array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? ''))));
        foreach ($hops as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) { break; }
            if (!self::trusted($ip)) { return $ip; }
        }
        return $remote;
    }

    /** True when the request came over https (directly, or as a trusted proxy says). @param array<string,mixed>|null $server */
    public static function isHttps(?array $server = null): bool
    {
        $server ??= $_SERVER;
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') { return true; }
        return self::trusted((string) ($server['REMOTE_ADDR'] ?? ''))
            && strtolower(trim(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
    }

    public static function trusted(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) { return false; }
        foreach (self::proxies() as $p) {
            if (self::inRange($ip, $p)) { return true; }
        }
        return false;
    }

    /** @return list<string> */
    public static function proxies(): array
    {
        $env = getenv('SCOURJET_TRUSTED_PROXIES');
        $list = is_string($env) && trim($env) !== '' ? explode(',', $env) : (array) (HttpSecurity::config()['trusted_proxies'] ?? []);
        $out = [];
        foreach ($list as $v) {
            $v = trim((string) $v);
            if ($v === '') { continue; }
            if (strtolower($v) === CloudflareRanges::TOKEN) { array_push($out, ...CloudflareRanges::all()); continue; }
            $out[] = $v;
        }
        return array_values(array_unique($out));
    }

    public static function inRange(string $ip, string $range): bool
    {
        [$net, $bits] = array_pad(explode('/', $range, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) { return false; }
        $bits = $bits === null ? strlen($a) * 8 : max(0, min(strlen($a) * 8, (int) $bits));
        $bytes = intdiv($bits, 8);
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) { return false; }
        $rest = $bits % 8;
        if ($rest === 0) { return true; }
        $mask = (0xFF << (8 - $rest)) & 0xFF;
        return (ord($a[$bytes]) & $mask) === (ord($b[$bytes]) & $mask);
    }
}
