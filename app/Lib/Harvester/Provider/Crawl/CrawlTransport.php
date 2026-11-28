<?php
namespace App\Lib\Harvester\Provider\Crawl;

use App\Lib\Harvester\Http\HttpResponse;

/**
 * One HTTP exchange with the crawl API (GET, POST and DELETE). The client reads the answer; a
 * transport only carries bytes and never logs a header (the key travels in one). A failure with
 * no answer (connection refused, timeout, DNS) throws a RuntimeException.
 *
 * Crawl calls do not go through the pass's RetryingTransport: a crawl 429 means "two jobs already
 * run on this account", not a page rate limit, and pausing the whole API host for the pass on it
 * would stop the pass's searches and page reads too. The client surfaces it as CrawlError BUSY.
 */
interface CrawlTransport
{
    /** @param array<string,string> $headers */
    public function send(string $method, string $url, array $headers = [], string $body = ''): HttpResponse;
}
