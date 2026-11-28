<?php
namespace App\Test\Paginate;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Paginate\CrawlerPaginator;
use App\Lib\Harvester\Provider\UjeebuProvider;
use PHPUnit\Framework\TestCase;

class CrawlerPaginatorTest extends TestCase
{
    private function paginator(): CrawlerPaginator
    {
        // html is supplied to next(), so the scraper is never called.
        return new CrawlerPaginator(new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'ujeebu-qa', 'http://gw', 'ApiKey', 'K', 0.0));
    }

    public function test_follows_rel_next(): void
    {
        $html = '<html><body><a rel="next" href="/dir?page=2">Suivant</a></body></html>';
        $next = $this->paginator()->next('https://x.test/dir?page=1', 1, $html);
        $this->assertSame('https://x.test/dir?page=2', $next);
    }

    public function test_follows_pager_number_when_no_rel_next(): void
    {
        $html = '<div class="pager"><a href="/dir?page=1">1</a><a href="/dir?page=2">2</a></div>';
        $next = $this->paginator()->next('https://x.test/dir?page=1', 1, $html);
        $this->assertSame('https://x.test/dir?page=2', $next);
    }

    public function test_returns_null_when_no_next_link(): void
    {
        $html = '<html><body><p>just text, no pager</p></body></html>';
        $this->assertNull($this->paginator()->next('https://x.test/dir', 1, $html));
    }
}
