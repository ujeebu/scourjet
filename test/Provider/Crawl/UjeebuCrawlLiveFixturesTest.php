<?php
namespace App\Test\Provider\Crawl;

use App\Lib\Harvester\Provider\Crawl\{CrawlError, CrawlHostTally, CrawlJobRecord, CrawlPage, CrawlRequest, UjeebuCrawlClient};
use PHPUnit\Framework\TestCase;

/**
 * The client against the live smoke's recordings (test/fixtures/crawl/live, 2026-11-17, the dev
 * account: a crawl of books.toscrape.com with max_pages 3 and max_credits 10, and a sitemap
 * listing of ujeebu.com's /docs/**), where they differ from the note's shapes: a page `in_progress`
 * with next_after already past it, the job stopped by max_credits after one page, the status's
 * own form of the request, errors [] when none, a finished job's cancel answered 409.
 */
final class UjeebuCrawlLiveFixturesTest extends TestCase
{
    private const JOB = 'c_559fac8b-4927-4bcc-b563-a91a774054da';
    private const SITEMAP_JOB = 'c_6c355d8a-b7e7-46fa-9744-e6d60f7e5578';

    private static function client(ScriptedCrawlTransport $http): UjeebuCrawlClient
    {
        return new UjeebuCrawlClient($http, 'https://api.example.test', 'TEST-KEY', 'ApiKey');
    }

    public function test_the_quotes_say_what_the_cap_allows(): void
    {
        $http = (new ScriptedCrawlTransport())->on('POST', '/crawl/quote', 'live/quote')->on('POST', '/crawl/quote', 'live/quote_html')->on('POST', '/crawl/quote', 'live/quote_sitemap');
        $c = self::client($http);
        $md = $c->quote(new CrawlRequest(['https://books.toscrape.com/'], maxPages: 3, maxCredits: 10));
        $this->assertSame([10.0, 10.0, 1, true], [$md->creditsPerPage, $md->creditsCeiling, $md->pagesWithinCeiling(), $md->js], 'markdown reads with JS, 10 a page: one page under 10 credits');
        $html = $c->quote(new CrawlRequest(['https://books.toscrape.com/'], maxPages: 3, maxCredits: 10, format: 'html', page: ['js' => false]));
        $this->assertSame([1.0, 3.0, 3, false], [$html->creditsPerPage, $html->creditsCeiling, $html->pagesWithinCeiling(), $html->js]);
        $sm = $c->quote(new CrawlRequest(['https://ujeebu.com/'], maxPages: 50, include: ['/docs/**'], mode: 'sitemap'));
        $this->assertSame([0.0, 23, 4, 23, false], [$sm->creditsCeiling, $sm->sitemapUrls, $sm->sitemapFiles, $sm->wouldList, $sm->sitemapTruncated]);
    }

    public function test_the_recorded_crawl_from_start_to_its_last_page(): void
    {
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl', 'live/start')->on('POST', '/crawl', 'live/start_replay')
            ->on('GET', '/crawl/' . self::JOB . '/pages?after=0&limit=50', 'live/pages_while_running')
            ->on('GET', '/crawl/' . self::JOB . '/pages?after=0&limit=2', 'live/pages_1')
            ->on('GET', '/crawl/' . self::JOB . '/pages?after=2', 'live/pages_2')
            ->on('GET', '/crawl/' . self::JOB, 'live/status_running')
            ->on('GET', '/crawl/' . self::JOB, 'live/status_finished');
        $c = self::client($http);
        $req = new CrawlRequest(['https://books.toscrape.com/'], maxPages: 3, maxCredits: 10);
        $key = CrawlJobRecord::idempotencyKey('smoke', $req->host(), $req->fingerprint());
        $job = $c->start($req, $key);
        $replay = $c->start($req, $key);
        $this->assertSame($job->jobId, $replay->jobId);
        $this->assertTrue($replay->idempotentReplay);
        $this->assertSame('processing', $replay->status, 'a replay gives the job as it is now');
        $rec = CrawlJobRecord::started('smoke', 'smoke', $req, $job, $key, null, 1_763_339_013);

        $running = $c->status(self::JOB);
        $this->assertTrue($running->isRunning());
        $this->assertSame(['status' => 'missing', 'http_status' => 404, 'crawl_delay_ms' => null, 'error' => null], $running->robots['books.toscrape.com']);
        $this->assertSame([], $running->errors, 'errors is [] when there are none');
        $this->assertSame(['https://books.toscrape.com/'], $running->request['seeds'], 'the status gives the request in the service\'s own form');

        // While the job runs: the one record is in progress, and next_after already points past it.
        $b = $c->pages(self::JOB, 0, 50);
        $this->assertSame(CrawlPage::IN_PROGRESS, $b->pages[0]->state);
        $this->assertSame(1, $b->nextAfter);
        $this->assertFalse($b->hasMore);
        $this->assertSame([], $b->settled());
        $this->assertSame(0, $b->settledCursor(), 'the cursor waits on the page being read');
        $rec = $rec->withPages($b, 1_763_339_015);
        $this->assertSame(0, $rec->cursor);
        $this->assertFalse($rec->exhausted);

        $done = $c->status(self::JOB);
        $this->assertTrue($done->finished);
        $this->assertSame('max_credits', $done->stopReason);
        $this->assertSame(10.0, $done->creditsUsed, 'stopped at its cap, not past it');
        $this->assertSame(['stopped' => 2], $done->errors);
        $this->assertSame(12, $done->seconds());
        $this->assertSame((int) strtotime('2026-11-20T00:23:45Z'), $done->expiresAt);
        $this->assertSame($done->completedAt + 72 * 3600, $done->expiresAt, 'kept 72 hours after completion');
        $rec = $rec->withJob($done, 1_763_339_030);
        $this->assertSame($done->expiresAt, $rec->contentsExpireAt(), 'the contents go with the archive');
        $this->assertSame($done->completedAt, $rec->completedAt);

        $pages = [];
        $after = $rec->cursor;
        do {
            $batch = $c->pages(self::JOB, $after, 2);
            $pages = [...$pages, ...$batch->settled()];
            $rec = $rec->withPages($batch, 1_763_339_031);
            $after = $batch->settledCursor();
        } while (!$rec->exhausted);
        $this->assertSame([[1, 'done', null], [2, 'skipped', 'stopped'], [3, 'skipped', 'stopped']],
            array_map(static fn(CrawlPage $p): array => [$p->seq, $p->state, $p->errorClass], $pages));
        $home = $pages[0];
        $this->assertSame([200, 0, null, 10.0, 2138, 1314, 73], [$home->httpStatus, $home->depth, $home->foundOn, $home->credits, $home->elapsedMs, $home->bytes, $home->linksTotal]);
        $this->assertCount(73, $home->links);
        $this->assertNull($home->title, 'a markdown page record carried no title');
        $this->assertStringContainsString('A Light in the', (string) $home->markdown);
        $this->assertSame('https://books.toscrape.com/', $pages[1]->foundOn);
        $this->assertSame(['books.toscrape.com' => CrawlHostTally::READ], CrawlHostTally::of($pages)->verdicts());
    }

    public function test_the_recorded_sitemap_listing_its_jobs_an_unknown_job_and_a_late_cancel(): void
    {
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl', 'live/start_sitemap')
            ->on('GET', '/crawl/' . self::SITEMAP_JOB . '/pages', 'live/pages_sitemap')
            ->on('GET', '/crawl/' . self::SITEMAP_JOB, 'live/status_sitemap')
            ->on('GET', '/crawl/c_doesnotexist000000', 'live/status_unknown')
            ->on('DELETE', '/crawl/' . self::SITEMAP_JOB, 'live/cancel_finished')
            ->on('GET', '/crawl', 'live/jobs_after');
        $c = self::client($http);
        $req = new CrawlRequest(['https://ujeebu.com/'], maxPages: 50, include: ['/docs/**'], mode: 'sitemap');
        $job = $c->listSitemap($req, 'sj-sitemap-0001');
        $this->assertSame(self::SITEMAP_JOB, $job->jobId);
        $status = $c->status(self::SITEMAP_JOB);
        $this->assertSame([0.0, 23, 0, 'completed'], [$status->creditsUsed, $status->count('listed'), $status->count('done'), $status->stopReason]);
        $listed = $c->pages(self::SITEMAP_JOB, 0, 50, false);
        $this->assertCount(23, $listed->settled());
        $this->assertSame([CrawlPage::LISTED], array_values(array_unique(array_map(static fn(CrawlPage $p): string => $p->state, $listed->pages))));
        $this->assertSame('https://ujeebu.com/sitemap.xml', $listed->pages[0]->foundOn);
        $this->assertTrue($listed->isLast());
        foreach ($listed->pages as $p) { $this->assertStringStartsWith('https://ujeebu.com/docs', $p->url); }

        try {
            $c->status('c_doesnotexist000000');
            $this->fail('unknown job');
        } catch (CrawlError $e) {
            $this->assertSame(CrawlError::GONE, $e->kind);
        }
        $late = $c->cancel(self::SITEMAP_JOB);
        $this->assertSame('completed', $late->status, 'a finished job answers 409 with its status: its state, not an error');
        $this->assertTrue($late->finished);
        $jobs = $c->jobs();
        $this->assertSame([self::SITEMAP_JOB, self::JOB], array_map(static fn($j): string => $j->jobId, $jobs));
        $this->assertSame([0.0, 10.0], array_map(static fn($j): float => $j->creditsUsed, $jobs));
        $this->assertSame(3, $jobs[1]->raw['pages_scheduled']);
    }
}
