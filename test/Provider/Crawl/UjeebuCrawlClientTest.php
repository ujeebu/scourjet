<?php
namespace App\Test\Provider\Crawl;

use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlError, CrawlHostTally, CrawlJobRecord, CrawlJobStore, CrawlPage, CrawlRequest, UjeebuCrawlClient};
use App\Lib\Harvester\Provider\ProviderInstance;
use PHPUnit\Framework\TestCase;

/**
 * The crawl client against recorded answers (test/fixtures/crawl/note: the integration note's
 * documented shapes): quote, a job's whole life, a cursor resumed by a later pass, every page
 * state, 429, an expired content and an account without crawl access. No network.
 */
final class UjeebuCrawlClientTest extends TestCase
{
    private const KEY = 'TEST-KEY-0123456789abcdef';

    private static function client(ScriptedCrawlTransport $http, ?CrawlAccess $access = null, string $account = 'default'): UjeebuCrawlClient
    {
        return new UjeebuCrawlClient($http, 'https://api.example.test', self::KEY, 'ApiKey', $access, $account);
    }

    private static function request(): CrawlRequest
    {
        return new CrawlRequest(['https://books.example.test/'], maxPages: 3, maxCredits: 10);
    }

    private static function tmpDir(string $name): string
    {
        $dir = sys_get_temp_dir() . '/sj_crawl_test_' . $name . '_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        return $dir;
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { unlink($f); } }
        rmdir($dir);
    }

    public function test_quote_gives_credits_a_page_and_the_ceiling_before_anything_starts(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', 'note/quote');
        $q = self::client($http)->quote(self::request());
        $this->assertSame(10.0, $q->creditsPerPage);
        $this->assertSame(10.0, $q->creditsCeiling, 'credits_per_page x max_pages, or max_credits when lower');
        $this->assertSame(1, $q->pagesWithinCeiling(), 'markdown at 10 a page under a 10-credit cap reads one page');
        $this->assertSame(['POST /crawl/quote'], $http->calls());
        $sent = $http->sent[0];
        $this->assertSame(self::KEY, $sent['headers']['ApiKey']);
        $body = json_decode($sent['body'], true);
        $this->assertSame(['https://books.example.test/'], $body['urls']);
        $this->assertSame(['max_depth' => 3, 'max_pages' => 3], $body['scope'], 'every limit is stated, defaults included');
        $this->assertSame(10, $body['max_credits']);

        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', 'note/quote_sitemap');
        $q = self::client($http)->quote(self::request()->sitemap());
        $this->assertSame(0.0, $q->creditsCeiling);
        $this->assertSame(23, $q->sitemapUrls);
        $this->assertSame(23, $q->wouldList);
        $this->assertSame(4, $q->sitemapFiles);
        $this->assertCount(1, $q->sitemapErrors);
        $body = json_decode($http->sent[0]['body'], true);
        $this->assertSame('sitemap', $body['mode']);
        $this->assertArrayNotHasKey('max_credits', $body, 'a sitemap listing has no page call to cap');
        $this->assertArrayNotHasKey('format', $body);
    }

    public function test_a_job_from_start_to_its_last_page_with_its_record_kept(): void
    {
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', 'note/quote')
            ->on('POST', '/crawl', 'note/start')
            ->on('GET', '/crawl/c_note0001', 'note/status_processing')
            ->on('GET', '/crawl/c_note0001', 'note/status_completed')
            ->on('GET', '/pages?after=0', 'note/pages_1')
            ->on('GET', '/pages?after=2', 'note/pages_2');
        $c = self::client($http);
        $store = new CrawlJobStore();
        $req = self::request();
        $now = 1_763_323_200;
        $quote = $c->quote($req);
        $key = CrawlJobRecord::idempotencyKey('pass-1', $req->host(), $req->fingerprint());
        $job = $c->start($req, $key);
        $this->assertSame('c_note0001', $job->jobId);
        $this->assertSame('pending', $job->status);
        $this->assertSame($key, $http->sent[1]['headers']['Idempotency-Key']);
        $rec = CrawlJobRecord::started('search-a', 'pass-1', $req, $job, $key, $quote, $now);
        $store->save($rec);

        $s = $c->status('c_note0001');
        $this->assertTrue($s->isRunning());
        $this->assertSame(1, $s->count('done'));
        $this->assertSame('missing', $s->robots['books.example.test']['status']);
        $s = $c->status('c_note0001');
        $this->assertTrue($s->finished);
        $this->assertSame('max_pages', $s->stopReason);
        $this->assertSame(30.0, $s->creditsUsed);
        $this->assertSame(['blocked' => 1], $s->errors);
        $this->assertSame(30, $s->seconds());
        $rec = $rec->withJob($s, $now + 40);

        $pages = [];
        $after = $rec->cursor;
        do {
            $batch = $c->pages('c_note0001', $after, 2);
            $pages = [...$pages, ...$batch->settled()];
            $rec = $rec->withPages($batch, $now + 45);
            $after = $batch->settledCursor();
        } while (!$rec->exhausted);
        $this->assertSame([1, 2, 3, 4], array_map(static fn(CrawlPage $p): int => $p->seq, $pages));
        $this->assertSame(4, $rec->cursor);
        $this->assertSame(4, $rec->pagesHandled);
        $this->assertFalse($rec->resumable($now + 50), 'read to its end: nothing left to resume');
        $store->save($rec);
        $this->assertNull($store->find('search-a', $req, $now + 50));
        $this->assertSame('c_note0001', $store->byJob('c_note0001')?->jobId);
        $this->assertSame([
            'POST /crawl/quote', 'POST /crawl', 'GET /crawl/c_note0001', 'GET /crawl/c_note0001',
            'GET /crawl/c_note0001/pages?after=0&limit=2&content=true', 'GET /crawl/c_note0001/pages?after=2&limit=2&content=true',
        ], $http->calls());
    }

    public function test_a_page_record_is_a_typed_value(): void
    {
        $http = (new ScriptedCrawlTransport())->on('GET', '/pages', 'note/pages_1')->on('GET', '/pages', 'note/pages_2');
        $b1 = self::client($http)->pages('c_note0001', 0, 2);
        $b2 = self::client($http)->pages('c_note0001', 2, 2);
        [$home, $page2] = $b1->pages;
        $this->assertSame('https://books.example.test/', $home->url);
        $this->assertSame(200, $home->httpStatus);
        $this->assertSame(0, $home->depth);
        $this->assertNull($home->foundOn);
        $this->assertSame(CrawlPage::DONE, $home->state);
        $this->assertSame(10.0, $home->credits);
        $this->assertSame(2140, $home->elapsedMs);
        $this->assertSame('All products | Books Example', $home->title);
        $this->assertSame(73, $home->linksTotal);
        $this->assertCount(2, $home->links);
        $this->assertStringStartsWith('# All products', (string) $home->markdown);
        $this->assertNull($home->html);
        $this->assertSame(64, strlen((string) $home->sha256));
        $this->assertSame(['https://books.example.test/catalogue/page-3.html'], $page2->links, 'a link given as an object reads as its address');
        $this->assertSame('https://books.example.test/', $page2->foundOn);
        $detail = $b2->pages[0];
        $this->assertSame('https://books.example.test/catalogue/a-light-in-the-attic_1000/', $detail->address(), 'the final address after a redirect');
        $this->assertTrue($b1->hasMore);
        $this->assertSame(2, $b1->nextAfter);
        $this->assertTrue($b2->isLast());
    }

    public function test_a_later_pass_resumes_the_same_job_from_its_cursor_and_pays_nothing_again(): void
    {
        $dir = self::tmpDir('resume');
        try {
            $req = self::request();
            $now = 1_763_323_200;
            // Pass 1 starts the job, reads one batch, and stops (its time ran out).
            $http1 = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/start')->on('GET', '/pages?after=0', 'note/pages_1');
            $c1 = self::client($http1);
            $key = CrawlJobRecord::idempotencyKey('pass-1', $req->host(), $req->fingerprint());
            $rec = CrawlJobRecord::started('search-a', 'pass-1', $req, $c1->start($req, $key), $key, null, $now);
            $rec = $rec->withPages($c1->pages($rec->jobId, $rec->cursor, 2), $now + 10);
            (new CrawlJobStore($dir))->save($rec);
            unset($c1, $rec);

            // Pass 2, another process: a bigger budget, the same host and scope. It finds the record and reads on.
            $later = new CrawlRequest(['https://books.example.test/'], maxPages: 50, maxCredits: 500);
            $found = (new CrawlJobStore($dir))->find('search-a', $later, $now + 3600);
            $this->assertNotNull($found, 'the same scope under another budget is the same job');
            $this->assertSame('c_note0001', $found->jobId);
            $this->assertSame(2, $found->cursor);
            $http2 = (new ScriptedCrawlTransport())->on('GET', '/pages?after=2', 'note/pages_2');
            $batch = self::client($http2)->pages($found->jobId, $found->cursor, 2);
            $found = $found->withPages($batch, $now + 3610)->withPass('pass-2', $now + 3610);
            (new CrawlJobStore($dir))->save($found);
            $this->assertSame(['GET /crawl/c_note0001/pages?after=2&limit=2&content=true'], $http2->calls(), 'no start, no quote: nothing paid twice');
            $this->assertSame([3, 4], array_map(static fn(CrawlPage $p): int => $p->seq, $batch->settled()));
            $this->assertSame(['pass-1', 'pass-2'], $found->passes);
            $this->assertTrue($found->exhausted);

            // Another scope on the same host, another search, or past the retention: not that job.
            $this->assertNull((new CrawlJobStore($dir))->find('search-b', $req, $now + 60));
            $other = new CrawlRequest(['https://books.example.test/'], maxPages: 3, maxCredits: 10, include: ['/catalogue/**']);
            $this->assertNull((new CrawlJobStore($dir))->find('search-a', $other, $now + 60));
            $fresh = CrawlJobRecord::started('search-c', 'pass-9', $req, \App\Lib\Harvester\Provider\Crawl\CrawlJob::fromArray(['job_id' => 'c_x', 'status' => 'pending']), $key, null, $now);
            $store = new CrawlJobStore($dir);
            $store->save($fresh);
            // Retention (Ujeebu, 2026-11-17): records and status 7 days from creation; contents 72 hours from completion.
            $this->assertNotNull($store->find('search-c', $req, $now + 72 * 3600), 'a job not completed yet: only the 7 days of its records bound it');
            $this->assertNull($store->find('search-c', $req, $now + 7 * 86400), 'records are kept 7 days from the creation');
            $done = $fresh->withJob(\App\Lib\Harvester\Provider\Crawl\CrawlJob::fromArray(['job_id' => 'c_x', 'status' => 'processing', 'completed_at' => $now + 3600]), $now + 3600);
            $this->assertSame($now + 3600 + 72 * 3600, $done->expiresAt(), 'contents are kept 72 hours from the completion');
            $store->save($done);
            $this->assertNotNull($store->find('search-c', $req, $now + 3600 + 71 * 3600));
            $this->assertNull($store->find('search-c', $req, $now + 3600 + 72 * 3600), 'past the contents: not resumable');
            $this->assertSame($now + 3600, CrawlJobRecord::fromArray($done->toArray())->completedAt, 'the completion is kept with the record');
            $this->assertSame(1, $store->prune($now + 76 * 3600), 'the completed job past its contents');
            $this->assertSame(1, $store->prune($now + 8 * 86400), 'and the other past its records');
        } finally {
            self::removeDir($dir);
        }
    }

    public function test_the_same_idempotency_key_returns_the_same_job(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/start')->on('POST', '/crawl', 'note/start_replay');
        $c = self::client($http);
        $req = self::request();
        $key = CrawlJobRecord::idempotencyKey('pass-1', $req->host(), $req->fingerprint());
        $a = $c->start($req, $key);
        $b = $c->start($req, $key);
        $this->assertSame($a->jobId, $b->jobId);
        $this->assertFalse($a->idempotentReplay);
        $this->assertTrue($b->idempotentReplay);
        $this->assertSame($http->sent[0]['headers']['Idempotency-Key'], $http->sent[1]['headers']['Idempotency-Key']);
        // Another pass, another host or another scope: another key.
        $this->assertNotSame($key, CrawlJobRecord::idempotencyKey('pass-2', $req->host(), $req->fingerprint()));
        $this->assertNotSame($key, CrawlJobRecord::idempotencyKey('pass-1', $req->host(), $req->sitemap()->fingerprint()), 'a sitemap listing and a crawl of one host are two jobs');
    }

    public function test_every_page_state_is_typed_and_a_refused_site_is_never_counted_empty(): void
    {
        $http = (new ScriptedCrawlTransport())->on('GET', '/pages', 'note/pages_states')->on('GET', '/pages', 'note/pages_sitemap');
        $c = self::client($http);
        $pages = $c->pages('c_note0002')->pages;
        $by = [];
        foreach ($pages as $p) { $by[$p->seq] = [$p->state, $p->errorClass]; }
        $this->assertSame([
            1 => ['done', null], 2 => ['failed', 'blocked'], 3 => ['skipped', 'robots'], 4 => ['failed', 'not_found'], 5 => ['failed', 'timeout'],
            6 => ['skipped', 'duplicate'], 7 => ['failed', 'busy'], 8 => ['skipped', 'stopped'], 9 => ['failed', 'error'],
        ], $by);
        $this->assertSame('1', $pages[5]->duplicateOf);
        $this->assertSame(10.0, $pages[5]->credits, 'a duplicate found after its read was still read: billed');
        $this->assertSame(0.0, $pages[2]->credits, 'robots-skipped pages are free');
        $tally = CrawlHostTally::of($pages);
        $this->assertSame([
            'site-a.example.test' => CrawlHostTally::READ,
            'site-b.example.test' => CrawlHostTally::REFUSED,    // blocked and robots: out of reach, not barren
            'site-c.example.test' => CrawlHostTally::MISSING,
            'site-d.example.test' => CrawlHostTally::TIMEOUT,
            'site-e.example.test' => CrawlHostTally::UNREAD,     // busy: the API's side
            'site-f.example.test' => CrawlHostTally::UNREAD,     // stopped: the job's side
            'site-g.example.test' => CrawlHostTally::FAILED,
        ], $tally->verdicts());
        $this->assertSame(['pages' => 2, 'credits' => 0.0, 'blocked' => 1, 'robots' => 1], $tally->counts('site-b.example.test'));

        $listed = $c->pages('c_note0003')->pages;
        $this->assertSame([CrawlPage::LISTED, CrawlPage::LISTED], array_map(static fn(CrawlPage $p): string => $p->state, $listed));
        $this->assertSame(['site.example.test' => CrawlHostTally::LISTED], CrawlHostTally::of($listed)->verdicts());
    }

    public function test_a_pending_record_holds_the_cursor_so_no_page_is_passed_over(): void
    {
        $http = (new ScriptedCrawlTransport())->on('GET', '/pages', 'note/pages_running');
        $b = self::client($http)->pages('c_note0001');
        $this->assertSame([1], array_map(static fn(CrawlPage $p): int => $p->seq, $b->settled()), 'page 3 waits until page 2 is settled');
        $this->assertSame(1, $b->settledCursor());
        $this->assertFalse($b->isLast(), 'a running job lists more later');
        $rec = CrawlJobRecord::started('s', 'p', self::request(), \App\Lib\Harvester\Provider\Crawl\CrawlJob::fromArray(['job_id' => 'c_note0001', 'status' => 'processing']), 'sj-key-00000001', null, 0);
        $rec = $rec->withPages($b, 5);
        $this->assertSame(1, $rec->cursor);
        $this->assertSame(1, $rec->pagesHandled);
        $this->assertFalse($rec->exhausted);
    }

    public function test_429_is_busy_with_its_retry_after_and_nothing_starts(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/busy_429')
            ->on('POST', '/crawl', new \App\Lib\Harvester\Http\HttpResponse(429, '{"error":"rate limit"}'));
        $c = self::client($http);
        try {
            $c->start(self::request(), 'sj-key-00000001');
            $this->fail('a third running job is refused');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::BUSY, $e->kind);
            $this->assertSame(5, $e->retryAfter);
            $this->assertStringContainsString('too many running crawl jobs (max 2)', $e->getMessage());
        }
        try {
            $c->start(self::request(), 'sj-key-00000001');
            $this->fail('busy');
        } catch (CrawlError $e) {
            $this->assertSame(UjeebuCrawlClient::DEFAULT_RETRY_AFTER, $e->retryAfter, 'no Retry-After: the default wait');
        }
        $this->assertCount(2, $http->sent, 'never retried or waited out by the client: the pass decides');
    }

    public function test_a_large_page_is_fetched_from_its_link_without_the_key_and_an_expired_one_says_so(): void
    {
        $http = (new ScriptedCrawlTransport())->on('GET', '/pages', 'note/pages_large')
            ->on('GET', 'content.example.test', 'note/content_link')
            ->on('GET', 'content.example.test', 'note/content_link_expired')
            ->on('GET', '/pages', 'note/pages_expired');
        $c = self::client($http);
        $b = $c->pages('c_note0001');
        $this->assertTrue($b->hasMore, 'fewer pages than asked: the 8 MB stop, not the end');
        $huge = $b->pages[1];
        $this->assertTrue($huge->contentElsewhere());
        $read = $c->content($huge, 'markdown');
        $this->assertSame("# A huge page\n\nIts whole text.", $read->markdown);
        $this->assertArrayNotHasKey('ApiKey', $http->sent[1]['headers'], 'the key never goes to the signed link');
        $this->assertSame([], $http->sent[1]['headers']);
        try {
            $c->content($huge, 'markdown');
            $this->fail('the link is past its time');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::EXPIRED, $e->kind);
            $this->assertStringNotContainsString('Signature', $e->getMessage());
        }
        $gone = $c->pages('c_note0001')->pages[0];
        $this->assertTrue($gone->contentExpired);
        $this->assertFalse($gone->contentElsewhere());
        $sent = count($http->sent);
        try {
            $c->content($gone, 'markdown');
            $this->fail('expired');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::EXPIRED, $e->kind);
        }
        $this->assertCount($sent, $http->sent, 'an expired content is not asked for');
    }

    public function test_an_account_without_crawl_access_is_noted_once_and_never_asked_again(): void
    {
        $clock = 1_763_323_200;
        $access = new CrawlAccess(null, 30, static function () use (&$clock): int { return $clock; });
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', 'note/no_access_403');
        $c = self::client($http, $access, 'workspace-1');
        try {
            $c->quote(self::request());
            $this->fail('no access');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::NO_ACCESS, $e->kind);
            $this->assertSame(403, $e->httpStatus);
            $this->assertStringContainsString('You cannot consume this service', $e->getMessage());
        }
        $this->assertFalse($access->known('workspace-1'));
        foreach (['quote', 'start', 'jobs', 'status'] as $call) {
            try {
                match ($call) {
                    'quote' => $c->quote(self::request()),
                    'start' => $c->start(self::request(), 'sj-key-00000001'),
                    'jobs' => $c->jobs(),
                    'status' => $c->status('c_note0001'),
                };
                $this->fail("$call: no access");
            } catch (CrawlError $e) {
                $this->assertSame(CrawlError::NO_ACCESS, $e->kind, $call);
            }
        }
        $this->assertFalse($c->hasAccess());
        $this->assertCount(1, $http->sent, 'recorded once, not retried');
        $this->assertNull($access->known('workspace-2'), 'another account is its own');

        // After the recheck time it is asked once more (a grant may have come).
        $clock += 31 * 86400;
        $http2 = (new ScriptedCrawlTransport())->on('GET', '/crawl', 'note/jobs');
        $this->assertTrue(self::client($http2, $access, 'workspace-1')->hasAccess());
        $this->assertTrue($access->known('workspace-1'));
    }

    public function test_a_plain_404_on_the_account_routes_is_no_access_but_on_a_job_route_the_job_is_gone(): void
    {
        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/no_access_404');
        try {
            self::client($http, $access)->start(self::request(), 'sj-key-00000001');
            $this->fail('no access');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::NO_ACCESS, $e->kind);
            $this->assertSame(404, $e->httpStatus);
        }
        $this->assertFalse($access->known('default'));

        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl/c_gone', new \App\Lib\Harvester\Http\HttpResponse(404, '{"error":"job not found"}'));
        try {
            self::client($http, $access)->status('c_gone');
            $this->fail('gone');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::GONE, $e->kind);
        }
        $this->assertNotFalse($access->known('default'), 'a gone job says nothing against the account');
    }

    public function test_access_is_get_crawl_200_or_a_plain_text_404_and_a_job_s_json_404_is_that_job_gone(): void
    {
        // Ujeebu's answers (2026-11-17): GET /crawl answers 200 with access, a plain-text 404 ("Cannot GET /crawl") without.
        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl', new \App\Lib\Harvester\Http\HttpResponse(200, '{"jobs":[]}', ['Content-Type' => 'application/json']));
        $this->assertTrue(self::client($http, $access)->hasAccess());
        $this->assertSame(['GET /crawl'], $http->calls());
        $this->assertTrue($access->known('default'));

        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl', new \App\Lib\Harvester\Http\HttpResponse(404, 'Cannot GET /crawl', ['Content-Type' => 'text/html']));
        $this->assertFalse(self::client($http, $access)->hasAccess());
        $this->assertFalse($access->known('default'), 'noted once');
        $this->assertFalse(self::client(new ScriptedCrawlTransport(), $access)->hasAccess(), 'and not asked again');

        // On a job's own route: the API's JSON error is the job gone; the plain-text 404 is the account without access.
        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl/c_doesnotexist000000', 'live/status_unknown');
        try { self::client($http, $access)->status('c_doesnotexist000000'); $this->fail('gone'); } catch (CrawlError $e) { $this->assertSame(CrawlError::GONE, $e->kind); }
        $this->assertNotFalse($access->known('default'));
        $access = new CrawlAccess();
        $http = (new ScriptedCrawlTransport())->on('GET', '/crawl/c_x', new \App\Lib\Harvester\Http\HttpResponse(404, 'Cannot GET /crawl/c_x', ['Content-Type' => 'text/html']));
        try { self::client($http, $access)->status('c_x'); $this->fail('no access'); } catch (CrawlError $e) { $this->assertSame(CrawlError::NO_ACCESS, $e->kind); }
        $this->assertFalse($access->known('default'));
    }

    public function test_errors_are_an_object_and_the_cursor_holds_with_or_without_the_api_s_cursor_fix(): void
    {
        // errors: {} when none, an object of pages by class otherwise (and [] as seen live before the answers).
        foreach (['{}' => [], '[]' => [], '{"blocked":2,"robots":1}' => ['blocked' => 2, 'robots' => 1]] as $json => $want) {
            $job = \App\Lib\Harvester\Provider\Crawl\CrawlJob::fromArray(['job_id' => 'c_1', 'status' => 'completed', 'errors' => json_decode($json, true)]);
            $this->assertSame($want, $job->errors);
        }
        $page = static fn(int $seq, string $state): array => ['seq' => $seq, 'url' => "https://books.example.test/p{$seq}", 'state' => $state] + ($state === 'done' ? ['markdown' => 'x'] : []);
        // Before the fix: next_after passes the page still in progress; the own cursor stops before it.
        $before = \App\Lib\Harvester\Provider\Crawl\CrawlPageBatch::fromArray(['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
            'pages' => [$page(1, 'done'), $page(2, 'in_progress'), $page(3, 'done')], 'next_after' => 3, 'has_more' => false], 0);
        $this->assertSame(1, $before->settledCursor());
        $this->assertFalse($before->isLast(), 'has_more false and not finished: poll later from the cursor');
        // After the fix: next_after stops before the first record not final; the own cursor is the API's.
        $after = \App\Lib\Harvester\Provider\Crawl\CrawlPageBatch::fromArray(['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
            'pages' => [$page(1, 'done')], 'next_after' => 1, 'has_more' => false], 0);
        $this->assertSame(1, $after->settledCursor());
        $more = \App\Lib\Harvester\Provider\Crawl\CrawlPageBatch::fromArray(['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
            'pages' => [$page(1, 'done'), $page(2, 'failed')], 'next_after' => 2, 'has_more' => true], 0);
        $this->assertSame(2, $more->settledCursor(), 'has_more true: call again from next_after');
        $this->assertFalse($more->isLast());
    }

    public function test_a_refused_body_names_the_apis_reason_and_the_key_is_in_no_message(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/refused_400')
            ->on('GET', '/crawl/c_note0001', new \App\Lib\Harvester\Http\HttpResponse(502, '<html>bad gateway</html>'))
            ->on('GET', '/crawl/c_note0001', new \App\Lib\Harvester\Http\HttpResponse(200, 'not json'));
        $c = self::client($http);
        $errors = [];
        foreach ([fn() => $c->start(self::request(), 'sj-key-00000001'), fn() => $c->status('c_note0001'), fn() => $c->status('c_note0001'), fn() => $c->status('c_none')] as $call) {
            try { $call(); } catch (CrawlError $e) { $errors[] = $e; }
        }
        $this->assertSame([CrawlError::REFUSED, CrawlError::UNAVAILABLE, CrawlError::UNAVAILABLE, CrawlError::UNAVAILABLE], array_map(static fn(CrawlError $e): string => $e->kind, $errors));
        $this->assertStringContainsString('unknown field \"max_page\"', json_encode($errors[0]->getMessage()));
        foreach ($errors as $e) { $this->assertStringNotContainsString(self::KEY, $e->getMessage()); }
    }

    public function test_cancel_and_the_jobs_list(): void
    {
        $http = (new ScriptedCrawlTransport())->on('DELETE', '/crawl/c_note0001', 'note/cancel')->on('GET', '/crawl', 'note/jobs');
        $c = self::client($http);
        $j = $c->cancel('c_note0001');
        $this->assertSame('cancelled', $j->status);
        $jobs = $c->jobs();
        $this->assertSame(['c_note0001', 'c_note0003'], array_map(static fn($j): string => $j->jobId, $jobs));
        $this->assertSame('sitemap', $jobs[1]->mode);
        $this->assertSame(['DELETE /crawl/c_note0001', 'GET /crawl'], $http->calls());
    }

    public function test_the_sitemap_listing_is_a_job_of_listed_addresses_with_no_page_call(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl', 'note/start');
        $req = new CrawlRequest(['https://site.example.test/docs/'], maxPages: 50, maxCredits: 500, include: ['/docs/**'], useSitemap: true);
        self::client($http)->listSitemap($req, 'sj-key-00000002');
        $body = json_decode($http->sent[0]['body'], true);
        $this->assertSame('sitemap', $body['mode']);
        $this->assertSame(['/docs/**'], $body['scope']['include']);
        $this->assertArrayNotHasKey('max_credits', $body);
        $this->assertArrayNotHasKey('use_sitemap', $body);
    }

    public function test_a_crawl_never_starts_without_its_hard_credit_cap(): void
    {
        $http = new ScriptedCrawlTransport();
        $this->expectException(\InvalidArgumentException::class);
        try {
            self::client($http)->start(new CrawlRequest(['https://books.example.test/']), 'sj-key-00000001');
        } finally {
            $this->assertSame([], $http->sent);
        }
    }

    public function test_a_client_is_built_for_an_ujeebu_instance_only(): void
    {
        $c = UjeebuCrawlClient::forInstance(new ProviderInstance('ujeebu-prod', 'ujeebu', 'UJEEBU_PROD_KEY', 'https://api.example.test', 'usd_per_1000_credits', 1.0), self::KEY, new ScriptedCrawlTransport());
        $this->assertInstanceOf(UjeebuCrawlClient::class, $c);
        $this->expectException(\InvalidArgumentException::class);
        UjeebuCrawlClient::forInstance(new ProviderInstance('serper', 'serper', 'SERPER_API_KEY', null, 'usd_per_1000_calls', 1.0), self::KEY);
    }
}
