<?php
namespace App\Lib\Harvester\Http\Go;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\Crawl\CrawlTransport;

/**
 * The crawl API's calls through the Go transport (the parked go_transport), as the crawl client makes them: admitted on
 * the key with the pass's other calls, sent once (a crawl's 429 is the account's two jobs, answered as BUSY by the
 * client, never retried or waited out), logged in the send log. A signed content link (another host, fetched without the
 * key) goes through $direct, as before: the key never goes to another address, and the transport sends only to Ujeebu.
 * A failure with no answer throws a RuntimeException naming the address without its query, as CurlCrawlTransport does.
 */
final class GoCrawlTransport implements CrawlTransport
{
    public function __construct(private readonly GoRoute $route, private readonly CrawlTransport $direct) {}

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        if (!$this->route->routes($url)) {
            return $this->direct->send($method, $url, $headers, $body);
        }
        try {
            return $this->route->send($method, $url, $headers, $body);
        } catch (\RuntimeException $e) {
            $q = strpos($url, '?');
            throw new \RuntimeException(strtoupper($method) . ' ' . ($q === false ? $url : substr($url, 0, $q)) . ' failed: ' . self::reason($e->getMessage(), $url), 0, $e);
        }
    }

    /** The failure without the address (the route's message names it in full). */
    private static function reason(string $message, string $url): string
    {
        return trim(str_replace(['HTTP GET failed for ' . $url . ':', 'HTTP POST failed for ' . $url . ':'], '', $message));
    }
}
