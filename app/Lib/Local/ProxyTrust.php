<?php
namespace App\Lib\Local;

/**
 * Which reverse proxies the gate believes, by exact address (SCOURJET_TRUSTED_PROXIES): no ranges, no names. From one of
 * them, X-Forwarded-Proto says whether the browser used https and X-Forwarded-For names the client; from anyone else
 * those headers, and every other forwarded header, are dropped before the app reads them (scrub). X-Forwarded-Host is
 * always dropped: the Host check reads the Host header only.
 */
final class ProxyTrust
{
    /** The forwarded headers, as $_SERVER names them. */
    private const FORWARDED = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PORT',
        'HTTP_X_FORWARDED_SERVER', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP', 'HTTP_X_CLIENT_IP'];

    /** What a trusted proxy may say. */
    private const FROM_PROXY = ['HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO'];

    /** @var list<string> packed addresses */
    private array $packed = [];

    /** @param list<string> $proxies */
    public function __construct(array $proxies)
    {
        foreach ($proxies as $p) {
            $p = trim((string) $p);
            if (filter_var($p, FILTER_VALIDATE_IP) !== false && ($b = @inet_pton($p)) !== false) { $this->packed[] = $b; }
        }
    }

    public static function fromConfig(): self
    {
        return new self(LocalConfig::trustedProxies());
    }

    public function trusts(string $ip): bool
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) { return false; }
        $b = @inet_pton($ip);
        return $b !== false && in_array($b, $this->packed, true);
    }

    /** @param array<string,mixed> $server */
    public function isHttps(array $server): bool
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') { return true; }
        return $this->trusts((string) ($server['REMOTE_ADDR'] ?? ''))
            && strtolower(trim(explode(',', (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https';
    }

    /** The client's address: REMOTE_ADDR, or behind a trusted proxy the nearest X-Forwarded-For hop that is not one. @param array<string,mixed> $server */
    public function client(array $server): string
    {
        $remote = (string) ($server['REMOTE_ADDR'] ?? '');
        if (!$this->trusts($remote)) { return $remote; }
        foreach (array_reverse(array_map('trim', explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')))) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) { break; }
            if (!$this->trusts($ip)) { return $ip; }
        }
        return $remote;
    }

    /** $server without the forwarded headers its peer may not send. @param array<string,mixed> $server @return array<string,mixed> */
    public function scrub(array $server): array
    {
        $keep = $this->trusts((string) ($server['REMOTE_ADDR'] ?? '')) ? self::FROM_PROXY : [];
        foreach (self::FORWARDED as $k) {
            if (!in_array($k, $keep, true)) { unset($server[$k]); }
        }
        return $server;
    }

    /** The request header names scrub() drops for this peer. @return list<string> */
    public function droppedHeaders(string $remote): array
    {
        $keep = $this->trusts($remote) ? self::FROM_PROXY : [];
        $out = [];
        foreach (self::FORWARDED as $k) {
            if (!in_array($k, $keep, true)) { $out[] = str_replace('_', '-', substr($k, 5)); }
        }
        return $out;
    }
}
