<?php
namespace App\Test\Provider\Crawl;

use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlFixtureRecorder, CrawlRequest};
use PHPUnit\Framework\TestCase;

/** A crawl body is checked against the API's limits before anything is sent. */
final class CrawlRequestTest extends TestCase
{
    /** @return iterable<string, array{0: callable}> */
    public static function outOfRange(): iterable
    {
        yield 'no start address' => [fn() => new CrawlRequest([])];
        yield '21 start addresses' => [fn() => new CrawlRequest(array_map(static fn(int $i): string => "https://a.test/$i", range(1, 21)))];
        yield 'not an http address' => [fn() => new CrawlRequest(['ftp://a.test/'])];
        yield 'max_pages 0' => [fn() => new CrawlRequest(['https://a.test/'], maxPages: 0)];
        yield 'max_pages 2001' => [fn() => new CrawlRequest(['https://a.test/'], maxPages: 2001)];
        yield 'max_depth 21' => [fn() => new CrawlRequest(['https://a.test/'], maxDepth: 21)];
        yield 'max_credits 0' => [fn() => new CrawlRequest(['https://a.test/'], maxCredits: 0)];
        yield 'concurrency 6' => [fn() => new CrawlRequest(['https://a.test/'], concurrency: 6)];
        yield 'a format of its own' => [fn() => new CrawlRequest(['https://a.test/'], format: 'pdf')];
        yield 'bm25 without a query' => [fn() => new CrawlRequest(['https://a.test/'], filter: 'bm25')];
        yield 'a pattern that is no path' => [fn() => new CrawlRequest(['https://a.test/'], include: ['docs/**'])];
        yield 'a page key the API refuses' => [fn() => new CrawlRequest(['https://a.test/'], page: ['scroll' => true])];
        yield 'proxy_country with markdown' => [fn() => new CrawlRequest(['https://a.test/'], page: ['proxy_country' => 'us'])];
        yield 'an unknown field' => [fn() => CrawlRequest::fromArray(['urls' => ['https://a.test/'], 'max_page' => 3])];
        yield 'an unknown scope field' => [fn() => CrawlRequest::fromArray(['urls' => ['https://a.test/'], 'scope' => ['max_page' => 3]])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outOfRange')]
    public function test_a_request_out_of_the_apis_limits_is_refused_before_a_call(callable $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    public function test_the_limits_themselves_are_accepted(): void
    {
        $r = new CrawlRequest(array_map(static fn(int $i): string => "https://a.test/$i", range(1, 20)), maxPages: 2000, maxDepth: 20, maxCredits: 1, concurrency: 5);
        $this->assertCount(20, $r->toArray()['urls']);
        $this->assertSame(2000, $r->toArray()['scope']['max_pages']);
        $this->assertSame(0, (new CrawlRequest(['https://a.test/'], maxDepth: 0))->toArray()['scope']['max_depth'], 'depth 0: the start addresses only');
    }

    public function test_a_body_reads_back_as_the_same_request(): void
    {
        $r = new CrawlRequest(['https://www.books.example.test/catalogue/'], maxPages: 40, maxDepth: 2, maxCredits: 100, format: 'html',
            include: ['/catalogue/**'], exclude: ['/catalogue/*/print'], page: ['js' => false]);
        $back = CrawlRequest::fromArray($r->toArray());
        $this->assertSame($r->toArray(), $back->toArray());
        $this->assertSame('books.example.test', $r->host(), 'www. is the same host');
        $this->assertSame(['https://a.test/'], CrawlRequest::fromArray(['url' => 'https://a.test/'])->urls, 'url is taken for a single address');
    }

    public function test_the_fingerprint_is_what_a_job_reads_not_how_much(): void
    {
        $a = new CrawlRequest(['https://a.test/'], maxPages: 10, maxCredits: 100, include: ['/docs/**']);
        $this->assertSame($a->fingerprint(), (new CrawlRequest(['https://a.test/'], maxPages: 500, maxCredits: 5000, include: ['/docs/**'], concurrency: 4))->fingerprint());
        $this->assertNotSame($a->fingerprint(), (new CrawlRequest(['https://a.test/'], maxPages: 10, maxCredits: 100, include: ['/blog/**']))->fingerprint());
        $this->assertNotSame($a->fingerprint(), (new CrawlRequest(['https://a.test/'], maxPages: 10, maxCredits: 100, include: ['/docs/**'], format: 'html'))->fingerprint());
        $this->assertNotSame($a->fingerprint(), $a->sitemap()->fingerprint());
    }

    public function test_a_cap_never_rises_above_the_pass_budget(): void
    {
        $r = new CrawlRequest(['https://a.test/'], maxCredits: 300);
        $this->assertSame(120, $r->cappedAt(120)->maxCredits);
        $this->assertSame(300, $r->cappedAt(900)->maxCredits);
        $this->assertSame(50, (new CrawlRequest(['https://a.test/']))->cappedAt(50)->maxCredits);
    }

    public function test_access_is_kept_per_account_in_its_file(): void
    {
        $dir = sys_get_temp_dir() . '/sj_crawl_access_' . bin2hex(random_bytes(4));
        $file = $dir . '/crawl-access.json';
        try {
            (new CrawlAccess($file))->noteNoAccess('workspace-1', 403, 'POST /crawl');
            (new CrawlAccess($file))->noteAccess('workspace-2');
            $a = new CrawlAccess($file);
            $this->assertFalse($a->known('workspace-1'));
            $this->assertTrue($a->known('workspace-2'));
            $this->assertNull($a->known('workspace-3'));
            $this->assertSame(403, $a->record('workspace-1')['status']);
        } finally {
            foreach ([$file, $file . '.lock'] as $f) { if (is_file($f)) { unlink($f); } }
            if (is_dir($dir)) { rmdir($dir); }
        }
    }

    public function test_a_recorded_fixture_keeps_no_key_no_signature_and_no_whole_page(): void
    {
        $dir = sys_get_temp_dir() . '/sj_crawl_rec_' . bin2hex(random_bytes(4));
        $key = 'SECRET-KEY-' . bin2hex(random_bytes(8));
        $inner = (new ScriptedCrawlTransport())->on('GET', '/pages', new \App\Lib\Harvester\Http\HttpResponse(200, (string) json_encode([
            'pages' => [['seq' => 1, 'url' => 'https://a.test/', 'state' => 'done', 'markdown' => str_repeat('x', 5000),
                'content_url' => 'https://store.test/p1.md?X-Amz-Signature=s3cr3t&X-Amz-Expires=60']], 'next_after' => 1, 'has_more' => false,
        ]), ['Content-Type' => 'application/json', 'Set-Cookie' => 'session=abc']));
        try {
            $rec = new CrawlFixtureRecorder($inner, $dir, 'test');
            $rec->next('pages');
            $rec->send('GET', 'https://api.test/crawl/c_1/pages?after=0', ['ApiKey' => $key]);
            $saved = (string) file_get_contents($dir . '/pages.json');
            $this->assertStringNotContainsString($key, $saved);
            $this->assertStringNotContainsString('s3cr3t', $saved);
            $this->assertStringNotContainsString('session=abc', $saved);
            $this->assertLessThan(2000, strlen($saved));
            $this->assertStringContainsString('SIGNATURE_SCRUBBED', $saved);
        } finally {
            if (is_file($dir . '/pages.json')) { unlink($dir . '/pages.json'); }
            if (is_dir($dir)) { rmdir($dir); }
        }
    }
}
