<?php
namespace App\Test\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\Crawl\CrawlTransport;

/**
 * A crawl transport answered from recorded answers (test/fixtures/crawl): each queued answer is
 * given to the first call whose method and address match, once. Every call is kept (method,
 * address, headers, body) so a test can say what was sent, and what was not.
 */
final class ScriptedCrawlTransport implements CrawlTransport
{
    /** @var list<array{method: string, match: string, response: HttpResponse}> */
    private array $queue = [];
    /** @var list<array{method: string, url: string, headers: array<string,string>, body: string}> */
    public array $sent = [];

    /** A recorded answer: test/fixtures/crawl/<name>.json ({status, headers, body | raw}). */
    public static function fixture(string $name): HttpResponse
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/crawl/' . $name . '.json'), true);
        $body = array_key_exists('raw', $d) ? (string) $d['raw'] : (string) json_encode($d['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return new HttpResponse((int) $d['status'], $body, (array) ($d['headers'] ?? []));
    }

    public function on(string $method, string $urlContains, HttpResponse|string $response): self
    {
        $this->queue[] = ['method' => strtoupper($method), 'match' => $urlContains, 'response' => is_string($response) ? self::fixture($response) : $response];
        return $this;
    }

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $this->sent[] = ['method' => strtoupper($method), 'url' => $url, 'headers' => $headers, 'body' => $body];
        foreach ($this->queue as $i => $q) {
            if ($q['method'] === strtoupper($method) && str_contains($url, $q['match'])) {
                unset($this->queue[$i]);
                return $q['response'];
            }
        }
        throw new \RuntimeException("no recorded answer for {$method} {$url}");
    }

    /** @return list<string> "METHOD path?query" of every call sent */
    public function calls(): array
    {
        return array_map(static fn(array $s): string => $s['method'] . ' ' . (string) parse_url($s['url'], PHP_URL_PATH)
            . (($q = (string) parse_url($s['url'], PHP_URL_QUERY)) !== '' ? '?' . $q : ''), $this->sent);
    }
}
