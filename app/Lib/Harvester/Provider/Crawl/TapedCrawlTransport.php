<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\SearchCall;

/**
 * A crawl transport whose calls go through the run's recording, as the search provider's do
 * (Llm\SearchCall): live, each answer is kept with the run's recording; in a replay, each comes
 * from it, in the order the run got them, and nothing reaches the network. Keyed by the method,
 * the path, the query and the body; no header is part of the key or the record (the key and the
 * Idempotency-Key travel in headers). A signed content link is kept without its signature: its
 * address alone keys it.
 */
final class TapedCrawlTransport implements CrawlTransport
{
    /** The provider name a crawl call is recorded under. */
    public const PROVIDER = 'crawl';

    public function __construct(private readonly CrawlTransport $inner) {}

    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        // A crawl route is keyed by its path and query; another host's link (a page's signed content) by its address alone.
        $signed = !str_starts_with($path, '/crawl') || $host === '';
        $endpoint = $signed ? CurlCrawlTransport::withoutQuery($url) : $path;
        $params = $signed ? [] : array_map(static fn($v): string => is_scalar($v) ? (string) $v : (string) json_encode($v), $query);
        return SearchCall::through(new SearchCall(self::PROVIDER, $method, $endpoint, $params, $body),
            fn(): HttpResponse => $this->inner->send($method, $url, $headers, $body));
    }
}
