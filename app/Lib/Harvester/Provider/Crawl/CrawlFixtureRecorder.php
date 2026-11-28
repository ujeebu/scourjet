<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;

/**
 * A CrawlTransport that passes every call through and keeps a scrubbed copy of the answers it is
 * told to keep, for the client's tests (bin/crawl-smoke.php --record). Kept: the method, the path
 * and query, the request body, the status, three answer headers (Content-Type, Retry-After,
 * Ujb-credits) and the decoded answer. Never kept: any request header (the key travels in one),
 * the signature of a signed link (its query is replaced), and page contents past a short head
 * (a fixture holds the shape of an answer, not a copy of a site).
 */
final class CrawlFixtureRecorder implements CrawlTransport
{
    /** Characters of a page's markdown or html kept in a fixture. */
    public const CONTENT_HEAD = 600;

    private string $name = '';

    public function __construct(private readonly CrawlTransport $inner, private readonly string $dir, private readonly string $origin) {}

    /** The fixture the next call is saved as (<dir>/<name>.json). */
    public function next(string $name): void
    {
        $this->name = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($name));
    }

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $resp = $this->inner->send($method, $url, $headers, $body);
        if ($this->name === '') { return $resp; }
        if (!is_dir($this->dir)) { mkdir($this->dir, 0755, true); }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = (string) parse_url($url, PHP_URL_QUERY);
        $keep = [];
        foreach (['Content-Type', 'Retry-After', 'Ujb-credits'] as $h) {
            if ($resp->header($h) !== null) { $keep[$h] = $resp->header($h); }
        }
        $decoded = json_decode($resp->body, true);
        $sent = json_decode($body, true);
        $doc = [
            '_origin' => $this->origin,
            'request' => ['method' => strtoupper($method), 'path' => $path . ($query !== '' ? '?' . $query : '')] + (is_array($sent) ? ['body' => $sent] : []),
            'status' => $resp->status,
            'headers' => $keep,
            'body' => is_array($decoded) ? self::scrub($decoded) : ['_unparsed_length' => strlen($resp->body)],
        ];
        file_put_contents($this->dir . '/' . $this->name . '.json', json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        $this->name = '';
        return $resp;
    }

    /** @param array<mixed> $d @return array<mixed> */
    public static function scrub(array $d): array
    {
        $out = [];
        foreach ($d as $k => $v) {
            if (is_array($v)) {
                $out[$k] = self::scrub($v);
            } elseif (is_string($v) && in_array($k, ['markdown', 'html'], true) && mb_strlen($v) > self::CONTENT_HEAD) {
                $out[$k] = mb_substr($v, 0, self::CONTENT_HEAD) . "\n[... " . (mb_strlen($v) - self::CONTENT_HEAD) . ' more characters, not kept in the fixture]';
            } elseif (is_string($v) && preg_match('#^https?://#i', $v) && str_contains($v, '?') && preg_match('/(sig|signature|token|expires|x-amz|key)=/i', $v)) {
                $out[$k] = CurlCrawlTransport::withoutQuery($v) . '?SIGNATURE_SCRUBBED';
            } else {
                $out[$k] = $v;
            }
        }
        return $out;
    }
}
