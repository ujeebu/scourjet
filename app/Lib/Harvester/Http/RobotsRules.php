<?php
namespace App\Lib\Harvester\Http;

/**
 * A site's robots.txt, read as RFC 9309 says, for the built-in fetcher: one file per origin (scheme,
 * host and port), read once and kept for this object's life (a pass).
 *
 * - The rules are those of the groups whose user-agent is ScourJet (case-insensitive, its version
 *   aside), else those of the * groups (records other than user-agent, allow and disallow do not
 *   end a group's user-agent lines); the longest matching pattern decides and allow wins a tie;
 *   `*` matches any characters and a final `$` the end; an empty Disallow allows all.
 * - The file is read up to MAX_BYTES (a line the cap cuts is not read).
 * - Its answer: 2xx, its rules; another 4xx (missing, gone), all allowed; a 5xx, a 429, a timeout or
 *   a network error, the origin is not fetched for the rest of the pass (the site cannot say what
 *   it allows). A redirect is followed up to MAX_REDIRECTS times, only to http or https, each target
 *   given to the caller's check first; a redirect it cannot follow is read as unreachable.
 */
final class RobotsRules
{
    /** Our product token, matched against each group's user-agent. */
    public const AGENT = 'ScourJet';
    /** The most bytes of a robots.txt read (RFC 9309: at least 500 KiB). */
    public const MAX_BYTES = 512000;
    /** Seconds a robots.txt may take (its transport is built with it). */
    public const TIMEOUT = 10;
    /** Redirects of a robots.txt followed (RFC 9309: at least five). */
    public const MAX_REDIRECTS = 5;

    /** @var array<string, list<array{allow: bool, pattern: string}>|false> origin => its rules, or false: not fetched */
    private array $origins = [];

    /** @param array<string,string> $headers sent with each robots.txt request (the fetcher's user agent) */
    public function __construct(private readonly HttpTransport $http, private readonly array $headers = []) {}

    /**
     * Whether the site's robots.txt lets ScourJet fetch $url (its own robots.txt is always allowed; an
     * address that is not http or https with a host never is).
     * @param (\Closure(string): bool)|null $mayFetch whether a redirect target of the robots.txt may be
     *        requested (the fetcher's private-address rule); null: any http or https target
     */
    public function allows(string $url, ?\Closure $mayFetch = null): bool
    {
        $p = parse_url($url);
        $host = WebAddress::host($url);
        if ($host === null || !is_array($p)) {
            return false;   // no http or https host to ask: never fetched
        }
        $scheme = strtolower((string) $p['scheme']);
        $port = isset($p['port']) && $p['port'] !== ($scheme === 'https' ? 443 : 80) ? ':' . $p['port'] : '';
        $origin = $scheme . '://' . $host . $port;
        $rules = $this->origins[$origin] ??= $this->read($origin, $mayFetch);
        $path = ($p['path'] ?? '') === '' ? '/' : $p['path'];
        if ($path === '/robots.txt') {
            return true;
        }
        return $rules !== false && self::decide($rules, $path . (isset($p['query']) ? '?' . $p['query'] : ''));
    }

    /**
     * The rules robots.txt gives $agent: its own groups' combined, else the * groups'.
     * @return list<array{allow: bool, pattern: string}>
     */
    public static function rules(string $robotsTxt, string $agent): array
    {
        $agent = strtolower($agent);
        /** @var list<array{agents: list<string>, rules: list<array{allow: bool, pattern: string}>}> $groups */
        $groups = [];
        $open = false;   // no rule since the last user-agent line: a following one joins its group
        $robotsTxt = str_starts_with($robotsTxt, "\xEF\xBB\xBF") ? substr($robotsTxt, 3) : $robotsTxt;   // a byte order mark
        foreach (preg_split('/\r\n|\r|\n/', $robotsTxt) ?: [] as $line) {
            $line = trim((string) preg_replace('/#.*/', '', $line));
            if (preg_match('/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m) !== 1) {
                continue;
            }
            $key = strtolower($m[1]);
            $value = trim($m[2]);
            if ($key === 'user-agent') {
                if (!$open) {
                    $groups[] = ['agents' => [], 'rules' => []];
                    $open = true;
                }
                $token = preg_match('/^[a-z_*-]+/i', $value, $t) === 1 ? strtolower($t[0]) : '';
                $groups[count($groups) - 1]['agents'][] = $token;
                continue;
            }
            if ($key !== 'allow' && $key !== 'disallow') {
                continue;   // other records (sitemap, crawl-delay, unknown) do not touch the groups (RFC 9309 2.2.4)
            }
            $open = false;
            if ($groups !== [] && $value !== '') {
                $groups[count($groups) - 1]['rules'][] = ['allow' => $key === 'allow', 'pattern' => self::normal($value)];
            }
        }
        foreach ([$agent, '*'] as $wanted) {
            $rules = [];
            foreach ($groups as $g) {
                if (in_array($wanted, $g['agents'], true)) {
                    foreach ($g['rules'] as $r) { $rules[($r['allow'] ? 'a' : 'd') . $r['pattern']] = $r; }
                }
            }
            if ($rules !== [] || self::named($groups, $wanted)) {
                return array_values($rules);
            }
        }
        return [];
    }

    /**
     * Whether $rules allow the path (with its query): the longest matching pattern decides, allow wins
     * a tie, and no match allows.
     * @param list<array{allow: bool, pattern: string}> $rules
     */
    public static function decide(array $rules, string $pathAndQuery): bool
    {
        $path = self::normal($pathAndQuery === '' ? '/' : $pathAndQuery);
        $best = -1;
        $allow = true;
        foreach ($rules as $r) {
            $len = strlen($r['pattern']);
            if (($len > $best || ($len === $best && $r['allow'])) && self::matches($r['pattern'], $path)) {
                $best = $len;
                $allow = $r['allow'];
            }
        }
        return $allow;
    }

    /** @return list<array{allow: bool, pattern: string}>|false the origin's rules, or false when it is not to be fetched */
    private function read(string $origin, ?\Closure $mayFetch): array|false
    {
        $at = $origin . '/robots.txt';
        for ($hop = 0; ; $hop++) {
            try {
                $resp = $this->http->get($at, $this->headers);
            } catch (\RuntimeException $e) {
                return self::unreachable($origin, $e->getMessage());
            }
            $to = $resp->redirectTo($at);
            if ($to !== null) {
                if ($hop >= self::MAX_REDIRECTS || WebAddress::host($to) === null || ($mayFetch !== null && !$mayFetch($to))) {
                    return self::unreachable($origin, 'a redirect it does not follow');
                }
                $at = $to;
                continue;
            }
            if ($resp->ok()) {
                return self::rules(self::capped($resp->body), self::AGENT);
            }
            if ($resp->status >= 400 && $resp->status < 500 && $resp->status !== 429) {
                return [];   // no robots.txt: every page allowed
            }
            return self::unreachable($origin, 'HTTP ' . $resp->status);
        }
    }

    private static function unreachable(string $origin, string $why): false
    {
        error_log("SJ robots: {$origin}/robots.txt could not be read ({$why}); the site is not fetched for the rest of the pass");
        return false;
    }

    /** The body up to MAX_BYTES; a body that reached the cap loses its last line, which the cap may have cut. */
    private static function capped(string $body): string
    {
        if (strlen($body) < self::MAX_BYTES) {
            return $body;
        }
        $body = substr($body, 0, self::MAX_BYTES);
        $nl = strrpos($body, "\n");
        return $nl === false ? '' : substr($body, 0, $nl + 1);
    }

    /** @param list<array{agents: list<string>}> $groups */
    private static function named(array $groups, string $agent): bool
    {
        foreach ($groups as $g) {
            if (in_array($agent, $g['agents'], true)) {
                return true;
            }
        }
        return false;
    }

    /** Whether $pattern (with `*` wildcards and an optional final `$`) matches $path from its start. */
    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $parts = explode('*', $anchored ? substr($pattern, 0, -1) : $pattern);
        $first = array_shift($parts);
        if (!str_starts_with($path, $first)) {
            return false;
        }
        $pos = strlen($first);
        if ($parts === []) {
            return !$anchored || $pos === strlen($path);
        }
        $last = (string) array_pop($parts);
        foreach ($parts as $part) {
            $at = $part === '' ? $pos : strpos($path, $part, $pos);
            if ($at === false) {
                return false;
            }
            $pos = $at + strlen($part);
        }
        return $anchored
            ? strlen($path) - strlen($last) >= $pos && str_ends_with($path, $last)
            : $last === '' || strpos($path, $last, $pos) !== false;
    }

    /** One form for comparing paths and patterns: %XX of an unreserved character decoded, other %XX in capitals, other bytes outside printable ASCII encoded. */
    private static function normal(string $s): string
    {
        $s = (string) preg_replace_callback('/%([0-9a-f]{2})/i', static function (array $m): string {
            $c = chr((int) hexdec($m[1]));
            return preg_match('/[A-Za-z0-9._~-]/', $c) === 1 ? $c : '%' . strtoupper($m[1]);
        }, $s);
        return (string) preg_replace_callback('/[^\x21-\x7e]/', static fn(array $m): string => sprintf('%%%02X', ord($m[0])), $s);
    }
}
