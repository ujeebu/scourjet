<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Harvester\Http\{HttpResponse, HttpTransport};

/**
 * The recorded answers of a data API (test/fixtures/data_apis/<api>/*.json, recorded by free calls, or built from the API's
 * documentation where the tape says so): a request is answered by the tape whose address and body (JSON, its keys in any order)
 * it repeats, a key's param (key, api_key) taken out of the address first; any other request fails the test (no network). A tape's
 * body is the answer's JSON, or its text (an XML feed) with its Content-Type. Scripted answers (a 429, a 503) may be queued
 * before the tapes, each answered once, in order. Every request is kept as it arrived, its headers too (a key's header), so a
 * test can say where a key went.
 */
final class TapeTransport implements HttpTransport
{
    /** Query params that carry a key: never part of a tape's address. */
    private const KEY_PARAMS = ['key', 'api_key', 'apikey', 'access_token'];

    /** @var array<string, HttpResponse> request key => its recorded answer */
    private array $tapes = [];
    /** @var list<HttpResponse|\Throwable> answered first, once each */
    private array $scripted = [];
    /** @var list<array{method: string, url: string, body: mixed, headers: array<string, string>}> every request, in order */
    public array $requests = [];

    /** @var list<array{0: string, 1: HttpResponse}> an address pattern and the answer a request matching it gets when no tape has it */
    private array $otherwise = [];
    /** @var list<string> the requests answered that way (none was recorded) */
    public array $unrecorded = [];

    /** @param string ...$apis the APIs whose tapes answer (one search may ask several) */
    public function __construct(string ...$apis)
    {
        foreach ($apis === [] ? ['ted'] : $apis as $api) {
            foreach (glob(dirname(__DIR__, 2) . '/fixtures/data_apis/' . $api . '/*.json') ?: [] as $f) {
                $t = json_decode((string) file_get_contents($f), true);
                if (!is_array($t['request'] ?? null)) { continue; }
                $this->tapes[self::key((string) $t['request']['url'], $t['request']['body'] ?? '')] = self::response($t['response']);
            }
        }
    }

    /** Requests whose address matches the pattern and no tape holds get this answer (counted in $unrecorded): the calls not recorded. */
    public function otherwise(string $pattern, HttpResponse $r): self
    {
        $this->otherwise[] = [$pattern, $r];
        return $this;
    }

    /** A tape's answer as the API gave it: its status, its body (JSON, or the text it holds) and its headers. @param array<string, mixed> $r */
    private static function response(array $r): HttpResponse
    {
        $body = $r['body'] ?? '';
        $headers = array_map('strval', (array) ($r['headers'] ?? []));
        if (is_string($body)) { return new HttpResponse((int) $r['status'], $body, $headers + ['Content-Type' => 'text/plain']); }
        return new HttpResponse((int) $r['status'], (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $headers + ['Content-Type' => 'application/json']);
    }

    /** The decoded answer of one tape (by its file name), for a test to read. @return array<string, mixed> */
    public static function answer(string $name, string $api = 'ted'): array
    {
        $body = self::tape($name, $api)['response']['body'];
        return is_array($body) ? $body : [];
    }

    /** The raw answer of one tape (an XML feed's text). */
    public static function raw(string $name, string $api = 'ted'): string
    {
        $body = self::tape($name, $api)['response']['body'];
        return is_string($body) ? $body : (string) json_encode($body);
    }

    /** The request body of one tape. @return array<string, mixed> */
    public static function body(string $name, string $api = 'ted'): array
    {
        return (array) self::tape($name, $api)['request']['body'];
    }

    /** The request address of one tape. */
    public static function url(string $name, string $api): string
    {
        return (string) self::tape($name, $api)['request']['url'];
    }

    /** @return array<string, mixed> */
    private static function tape(string $name, string $api): array
    {
        return (array) json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/data_apis/' . $api . '/' . $name . '.json'), true);
    }

    public function then(HttpResponse|\Throwable $r): self
    {
        $this->scripted[] = $r;
        return $this;
    }

    public function get(string $url, array $headers = []): HttpResponse
    {
        return $this->answerFor('GET', $url, '', $headers);
    }

    public function post(string $url, array $headers = [], string $body = ''): HttpResponse
    {
        return $this->answerFor('POST', $url, $body, $headers);
    }

    /** @param array<string, string> $headers */
    private function answerFor(string $method, string $url, string $body, array $headers): HttpResponse
    {
        $decoded = json_decode($body, true);
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => is_array($decoded) ? $decoded : $body, 'headers' => $headers];
        if ($this->scripted !== []) {
            $next = array_shift($this->scripted);
            if ($next instanceof \Throwable) { throw $next; }
            return $next;
        }
        $k = self::key(self::withoutKey($url), is_array($decoded) ? $decoded : $body);
        if (isset($this->tapes[$k])) { return $this->tapes[$k]; }
        foreach ($this->otherwise as [$pattern, $r]) {
            if (preg_match($pattern, self::withoutKey($url)) === 1) { $this->unrecorded[] = self::withoutKey($url); return $r; }
        }
        throw new \RuntimeException("TapeTransport: no recorded answer for $method " . self::withoutKey($url) . ' ' . $body);
    }

    /** An address with a key's params taken out (a tape never holds a key). */
    public static function withoutKey(string $url): string
    {
        $q = parse_url($url, PHP_URL_QUERY);
        if (!is_string($q) || $q === '') { return $url; }
        $kept = array_filter(explode('&', $q), static fn(string $p): bool => !in_array(strtolower(rawurldecode(explode('=', $p, 2)[0])), self::KEY_PARAMS, true));
        return substr($url, 0, (int) strpos($url, '?')) . ($kept === [] ? '' : '?' . implode('&', $kept));
    }

    private static function key(string $url, mixed $body): string
    {
        return sha1($url . '|' . json_encode(self::sorted($body === null ? '' : $body), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function sorted(mixed $v): mixed
    {
        if (!is_array($v)) { return $v; }
        if (!array_is_list($v)) { ksort($v); }
        return array_map([self::class, 'sorted'], $v);
    }
}
