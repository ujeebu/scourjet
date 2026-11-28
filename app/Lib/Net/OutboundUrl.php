<?php
namespace App\Lib\Net;

/**
 * The guard on an address a person types that the server itself then calls (Settings, Notifications: the webhook). The
 * server must never be made to call into a private network, itself, or a cloud metadata service (server-side request
 * forgery), so an address may be called only when:
 *  - it is http or https, on a standard port (none written, 443 or 80), with no name or password in it, and its host is a
 *    plain name of two labels or more (not localhost, .local, .internal and the like) or a plain IP address (never the
 *    numeric forms curl also reads, such as 2130706433 or 0x7f.1);
 *  - every address its name resolves to (A and AAAA) is a public one (isPublic: not private, loopback, link-local,
 *    shared, multicast, reserved, documentation, metadata; IPv6 only inside 2000::/3, without its special ranges) and
 *    none is one of this server's own (its interfaces), nor is the name ScourJet's own (SCOURJET_PUBLIC_URL's host).
 * It is checked when the address is saved, and again just before each call (inspect()), which then pins the connection
 * to the addresses just checked (curlOptions(): CURLOPT_RESOLVE, no redirect, no proxy, http and https only), so a name
 * that answers a public address at the check and a private one a moment later (DNS rebinding) reaches nothing but the
 * address that was checked.
 *
 * Self-hosted, SCOURJET_ALLOW_PRIVATE_WEBHOOKS=1 lets an install call its own network (a webhook on the same machine or
 * the office network, any port); the metadata addresses stay refused. The hosted edition ignores it.
 */
final class OutboundUrl
{
    public const INVALID = 'Enter a valid URL (https://...).';
    public const SCHEME = 'Use an https (or http) address.';
    public const PORT = 'Use the standard web port: leave the port out, or use 443 or 80.';
    public const USERINFO = 'Leave the name and password out of the address.';
    public const NUMERIC = 'Write the host as a name, or as a plain IP address.';
    public const PRIVATE = 'That address is not on the public internet (a private network, this server or a cloud metadata service). Use a public address.';
    public const OWN = 'That is ScourJet\'s own address. Use the address of your webhook.';
    public const UNRESOLVED = 'That host has no address. Check the URL.';

    /** Self-hosted only: 1 lets the webhook call the install's own network (see the class). */
    public const PRIVATE_OK_ENV = 'SCOURJET_ALLOW_PRIVATE_WEBHOOKS';

    /** Names that only mean something inside a network. */
    private const LOCAL_SUFFIXES = ['localhost', 'local', 'localdomain', 'internal', 'intranet', 'lan', 'home', 'corp', 'home.arpa', 'arpa'];

    /** IPv4 ranges that are not public (RFC 6890 and its updates), metadata services included. */
    private const V4_REFUSED = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        '224.0.0.0/4', '240.0.0.0/4'];

    /** IPv6: only global unicast (2000::/3) is public, less these (Teredo, ORCHID and the IETF's own, documentation, 6to4). */
    private const V6_GLOBAL = '2000::/3';
    private const V6_REFUSED = ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20'];

    /** The cloud metadata services, refused even when SCOURJET_ALLOW_PRIVATE_WEBHOOKS is on. */
    private const METADATA = ['169.254.169.254', '169.254.170.2', '100.100.100.200', '192.0.0.192', 'fd00:ec2::254'];

    /** @var (\Closure(string): list<string>)|null test seam: a host's addresses */
    private static ?\Closure $resolver = null;

    /** @var list<string>|null this server's addresses (tests set them; else read from its interfaces once) */
    private static ?array $own = null;

    /** Tests: resolve hosts with $r instead of the system's resolver (null: the system's again). */
    public static function resolveWith(?\Closure $r): void
    {
        self::$resolver = $r;
    }

    /** Tests: this server's own addresses (null: read them from the interfaces again). @param list<string>|null $addresses */
    public static function ownAddresses(?array $addresses): void
    {
        self::$own = $addresses === null ? null : array_values(array_filter(array_map([self::class, 'norm'], $addresses)));
    }

    /** Null when the server may call $url now, else why not, in one sentence for the form. */
    public static function refusal(string $url): ?string
    {
        return self::inspect($url)['why'];
    }

    /**
     * The check, with what a call needs: why it is refused (null: it may be called), the host and port, and the addresses
     * it was checked against (empty for an IP address written as such). Resolves the host each time it is asked.
     *
     * @return array{why: ?string, host: string, port: int, addresses: list<string>}
     */
    public static function inspect(string $url, ?bool $privateOk = null): array
    {
        $no = static fn(string $why): array => ['why' => $why, 'host' => '', 'port' => 0, 'addresses' => []];
        $url = trim($url);
        // $privateOk: a caller's own switch for the install's own network (the built-in fetcher's), never hosted; null: the webhook's.
        $privateOk = $privateOk === null ? self::privateOk() : ($privateOk && !\App\Lib\Account\Edition::isHosted());
        if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) { return $no(self::INVALID); }
        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $url, $m) === 1 && !in_array(strtolower($m[1]), ['http', 'https'], true)) { return $no(self::SCHEME); }
        if (preg_match('#^https?://#i', $url) !== 1) { return $no(self::INVALID); }
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['host']) || $p['host'] === '') { return $no(self::INVALID); }
        if (isset($p['user']) || isset($p['pass'])) { return $no(self::USERINFO); }
        $host = strtolower(rtrim((string) $p['host'], '.'));
        $literal = null;
        if (str_starts_with($host, '[')) {
            $inner = substr($host, 1, -1);
            if (!str_ends_with($host, ']') || filter_var($inner, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) { return $no(self::INVALID); }
            $literal = self::norm($inner);
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $literal = $host;
        } else {
            $labels = explode('.', $host);
            // A last label of digits or hex is an address in a form curl reads too (2130706433, 0x7f.1, 127.1, 010.0.0.1).
            if (preg_match('/^(?:0x[0-9a-f]*|[0-9]+)$/i', (string) end($labels)) === 1) { return $no(self::NUMERIC); }
            // One label alone (intranet, n8n, metadata) is a name of the local network: its search domains complete it.
            $single = preg_match('/^[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/', $host) === 1;
            if (!$single && (strlen($host) > 253
                    || preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host) !== 1)) {
                return $no(self::INVALID);
            }
            if ($single && !$privateOk) { return $no(self::PRIVATE); }
            if (!$privateOk) {
                foreach (self::LOCAL_SUFFIXES as $s) {
                    if ($host === $s || str_ends_with($host, '.' . $s)) { return $no(self::PRIVATE); }
                }
            }
            if (self::ownHost($host)) { return $no(self::OWN); }
        }
        $scheme = strtolower((string) $p['scheme']);
        $port = isset($p['port']) ? (int) $p['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) { return $no(self::INVALID); }

        $addresses = $literal !== null ? [$literal] : self::resolve($host);
        if ($addresses === []) { return $no(self::UNRESOLVED); }
        $own = self::serverAddresses();
        foreach ($addresses as $a) {
            if (in_array($a, self::METADATA, true)) { return $no(self::PRIVATE); }
            if ($privateOk) { continue; }
            if (!self::isPublic($a)) { return $no(self::PRIVATE); }
            if (in_array($a, $own, true)) { return $no(self::PRIVATE); }
        }
        // The port last: where an address points matters more to the person than its port.
        if (!$privateOk && !in_array($port, [80, 443], true)) { return $no(self::PORT); }
        return ['why' => null, 'host' => $host, 'port' => $port, 'addresses' => $literal !== null ? [] : $addresses];
    }

    /**
     * The curl options of a call to an address inspect() allowed: pinned to the addresses it checked (no lookup of its
     * own, so no second answer), no redirect, http and https only, no proxy from the environment. Refuses a refused one.
     *
     * @param array{why: ?string, host: string, port: int, addresses: list<string>} $checked
     * @return array<int, mixed>
     */
    public static function curlOptions(array $checked): array
    {
        if (($checked['why'] ?? null) !== null || ($checked['host'] ?? '') === '') {
            throw new \LogicException('OutboundUrl::curlOptions: the address was refused');
        }
        $o = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS      => 0,
            CURLOPT_PROXY          => '',
            CURLOPT_NOPROXY        => '*',
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $o[CURLOPT_PROTOCOLS_STR] = 'http,https';
            $o[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
        } else {
            $o[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        }
        if ($checked['addresses'] !== []) {
            $pins = array_map(static fn(string $a): string => str_contains($a, ':') ? '[' . $a . ']' : $a, $checked['addresses']);
            $o[CURLOPT_RESOLVE] = [$checked['host'] . ':' . $checked['port'] . ':' . implode(',', $pins)];
        }
        return $o;
    }

    /** True when $ip is a public unicast address: one the public internet routes to, not a private or special one. */
    public static function isPublic(string $ip): bool
    {
        $n = self::norm($ip);
        if ($n === '') { return false; }
        if (filter_var($n, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::V4_REFUSED as $cidr) {
                if (self::inCidr($n, $cidr)) { return false; }
            }
            return true;
        }
        if (!self::inCidr($n, self::V6_GLOBAL)) { return false; }
        foreach (self::V6_REFUSED as $cidr) {
            if (self::inCidr($n, $cidr)) { return false; }
        }
        return true;
    }

    /** Whether $ip is inside $cidr (both of one family). */
    private static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = explode('/', $cidr);
        $a = @inet_pton($ip);
        $b = @inet_pton($net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) { return false; }
        $bits = (int) $bits;
        $whole = intdiv($bits, 8);
        if (strncmp($a, $b, $whole) !== 0) { return false; }
        if ($bits % 8 === 0) { return true; }
        $mask = (0xff << (8 - $bits % 8)) & 0xff;
        return (ord($a[$whole]) & $mask) === (ord($b[$whole]) & $mask);
    }

    /** An address in one spelling (IPv6 compressed, lower case), '' when it is none. */
    private static function norm(string $ip): string
    {
        $bin = @inet_pton(trim($ip, "[] \t"));
        return $bin === false ? '' : (string) inet_ntop($bin);
    }

    /** @return list<string> the addresses $host resolves to (A and AAAA), each once */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            $found = (self::$resolver)($host);
        } else {
            // The suite reaches no host but this machine's (NoNetwork): a test that saves a webhook gives its own resolver.
            NoNetwork::check('https://' . $host . '/', 'the webhook address check');
            $found = @gethostbynamel($host) ?: [];
            $six = @dns_get_record($host, DNS_AAAA);
            foreach (is_array($six) ? $six : [] as $r) {
                if (isset($r['ipv6'])) { $found[] = (string) $r['ipv6']; }
            }
        }
        return array_values(array_unique(array_filter(array_map([self::class, 'norm'], (array) $found))));
    }

    /** @return list<string> this server's own addresses, from its network interfaces */
    private static function serverAddresses(): array
    {
        if (self::$own !== null) { return self::$own; }
        $out = [];
        foreach (function_exists('net_get_interfaces') ? (@net_get_interfaces() ?: []) : [] as $if) {
            foreach ((array) ($if['unicast'] ?? []) as $u) {
                $a = self::norm((string) ($u['address'] ?? ''));
                if ($a !== '') { $out[] = $a; }
            }
        }
        return self::$own = array_values(array_unique($out));
    }

    /** True when $host is ScourJet's own site (the public address's host, or www. of it). */
    private static function ownHost(string $host): bool
    {
        $own = strtolower((string) parse_url(\App\Lib\Account\Edition::publicUrl(), PHP_URL_HOST));
        $own = preg_replace('/^www\./', '', rtrim($own, '.'));
        return $own !== '' && in_array($host, [$own, 'www.' . $own], true);
    }

    /** SCOURJET_ALLOW_PRIVATE_WEBHOOKS=1, self-hosted only. */
    private static function privateOk(): bool
    {
        return getenv(self::PRIVATE_OK_ENV) === '1' && !\App\Lib\Account\Edition::isHosted();
    }
}
