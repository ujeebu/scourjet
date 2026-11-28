<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\ActionLoop;
use App\Lib\Engine\Run\ActionModel;
use App\Lib\Engine\Run\LoopParts;
use App\Lib\Engine\Run\PlanPriors;
use App\Lib\Engine\Run\Reconsideration;
use App\Lib\Engine\Run\StopRules;
use App\Lib\Harvester\Campaign\CrawlTool;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlJobStore, UjeebuCrawlClient};
use App\Lib\Harvester\Read\PageCache;
use App\Test\Provider\Crawl\ScriptedCrawlTransport;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A source stopped on engine v2 is crawled no more (the iPhone canary of 2026-11-24: after the person accepted "Stop reading
 * amazon.com's pages", the crawl tool read on from an earlier pass's crawl job there). A stopped host's crawl job, of this
 * pass or an earlier one, is never polled again and its pages never read; one still running is cancelled; none is started
 * for it. The crawl tool is v1's (crawl_tool), its jobs ordered as before (v2_crawl off).
 */
final class StoppedSourceCrawlTest extends TestCase
{
    private const LISTING = 'https://dir.example.test/firms/lyon';
    private string $dir;
    private string|false $parked;
    private PageCache $cache;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_stopcrawl_');
        $this->parked = getenv('SJ_PARKED_ON');
        putenv('SJ_PARKED_ON');
        $this->cache = new PageCache($this->dir . '/cache');
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        TestDir::remove($this->dir, 'sj_stopcrawl_');
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }

    /** The plan's listing (8 firms) whose saved copy links 6 more pages its paging does not find; a crawl of them still running. */
    private function rig(): array
    {
        $pages = [self::LISTING => array_map(static fn(int $i): array => ['name' => "Firm 1-$i", 'phone' => '0400000' . $i], range(1, 8))];
        $crawled = [];
        foreach (range(2, 7) as $p) {
            $pages[self::LISTING . '?page=' . $p] = array_map(static fn(int $i): array => ['name' => "Firm $p-$i", 'phone' => '04' . $p . '0000' . $i], range(1, 2));
            $crawled[] = ['seq' => $p - 1, 'url' => self::LISTING . '?page=' . $p, 'state' => 'done', 'depth' => 0, 'credits' => 10, 'http_status' => 200,
                'markdown' => "# Firms\n- a firm", 'links' => []];
        }
        $rig = LoopRig::make([], $pages);
        $rig->frontier->add(new Cursor(Cursor::LISTING, self::LISTING, 'dir.example.test', ['query' => 'firms in lyon'], Cursor::FROM_PLAN));
        $this->cache->put(self::LISTING, 'markdown-full', "# Firms in Lyon\n" . implode("\n", array_map(static fn(int $p): string => '- [' . $p . '](' . self::LISTING . '?page=' . $p . ')', range(2, 7))), 10, 'markdown');
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::json(200, ['estimate' => true, 'mode' => 'crawl', 'format' => 'markdown', 'js' => true, 'credits_per_page' => 10,
                'max_pages' => 6, 'max_depth' => 2, 'max_credits' => 200, 'credits_ceiling' => 60]))
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']))
            ->on('GET', '/crawl/c_1/pages?after=0', self::json(200, ['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
                'pages' => array_slice($crawled, 0, 1), 'next_after' => 1, 'has_more' => false]))
            ->on('GET', '/crawl/c_1/pages?after=1', self::json(200, ['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
                'pages' => array_slice($crawled, 1, 1), 'next_after' => 2, 'has_more' => false]))
            ->on('GET', '/crawl/c_1/pages?after=2', self::json(200, ['job_id' => 'c_1', 'status' => 'processing', 'finished' => false,
                'pages' => array_slice($crawled, 2), 'next_after' => 6, 'has_more' => false]))
            ->on('GET', '/crawl/c_1', self::json(200, ['job_id' => 'c_1', 'status' => 'processing', 'finished' => false, 'credits_used' => 20]))
            ->on('DELETE', '/crawl/c_1', self::json(200, ['job_id' => 'c_1', 'status' => 'cancelled', 'finished' => true, 'credits_used' => 20]));
        return [$rig, $http];
    }

    private function tool(LoopRig $rig, ScriptedCrawlTransport $http, string $pass): CrawlTool
    {
        $client = new UjeebuCrawlClient($http, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        $tool = new CrawlTool($client, new CrawlJobStore($this->dir . '/jobs'), $this->cache, $rig->meter, [], [], new HostKnowledge(), 'firm', 'search', 'ds1', $pass,
            ['lyon', 'firms'], ['max_credits' => 2000, 'target_rows' => 0], ['poll_seconds' => 0, 'pause_after_pages' => 100, 'max_pages' => 30, 'poll_every_steps' => 1], [], 10,
            'ujeebu-prod', 1.0, static fn(): int => 1_795_000_000, static function (int $s): void {});
        $rig->stepper->useCrawl($tool, $rig->tally);
        return $tool;
    }

    /** @return list<string> the crawl calls of $http from the $from-th on */
    private static function callsFrom(ScriptedCrawlTransport $http, int $from): array
    {
        return array_slice($http->calls(), $from);
    }

    public function test_a_host_the_person_stopped_is_not_read_on_from_an_earlier_passs_crawl_job_nor_crawled_again(): void
    {
        [$rig, $http] = $this->rig();
        $this->tool($rig, $http, 'pass1');
        (new ActionLoop(new ActionModel(new PlanPriors())))->run($rig->parts());
        $root = array_values(array_filter($rig->frontier->all(), static fn(Cursor $c): bool => CrawlTool::isRoot($c)));
        $this->assertCount(1, $root, 'the first pass started a crawl of the productive host');
        $this->assertTrue($root[0]->isOpen(), 'its job still runs: a later pass reads on from it');

        // The next pass: the person accepted "Stop reading dir.example.test's pages" (V2Pass applies it before the loop).
        $before = count($http->calls());
        $read = count($rig->read);
        $tool = $this->tool($rig, $http, 'pass2');
        $m = new ActionModel(new PlanPriors());
        $m->leaveForPerson('page:dir.example.test', "dir.example.test's pages");
        $rig->notices = [];
        (new ActionLoop($m))->run($rig->parts());

        $this->assertSame([], array_values(array_filter(self::callsFrom($http, $before), static fn(string $c): bool => str_contains($c, '/crawl'))),
            'its earlier job never polled, no new one quoted or started');
        $this->assertSame($read, count($rig->read), 'none of its pages read');
        $this->assertSame([], array_values(array_filter($rig->notices, static fn(string $n): bool => str_contains($n, 'Reading on from the crawl job'))));
        $this->assertSame([], array_values(array_filter($tool->trace()['decisions'], static fn(array $d): bool => in_array($d['action'], ['start', 'resume'], true))));
    }

    public function test_a_host_left_while_its_crawl_runs_has_its_job_cancelled_and_its_pages_unread(): void
    {
        [$rig, $http] = $this->rig();
        $tool = $this->tool($rig, $http, 'pass1');
        // The person's "stop" taken after the first batch, while the job still runs and has pages left to hand on.
        $stop = new class implements Reconsideration {
            private bool $done = false;
            public function between(LoopParts $p, ActionModel $m, string $trigger): int
            {
                if (!$this->done) { $this->done = $m->leaveForPerson('page:dir.example.test', "dir.example.test's pages"); }
                return 0;
            }
            public function beforeRound(LoopParts $p, ActionModel $m, int $round): int { return 0; }
            public function trace(): array { return []; }
        };
        (new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), $stop))->run($rig->parts());

        $calls = $http->calls();
        $cancel = array_search('DELETE /crawl/c_1', $calls, true);
        $this->assertIsInt($cancel, 'the job still running is cancelled: no billing runs on');
        $this->assertSame([], array_values(array_filter(array_slice($calls, $cancel + 1), static fn(string $c): bool => str_contains($c, '/crawl'))),
            'never polled again, and no new job');
        $crawled = array_values(array_filter($rig->read, static fn(string $u): bool => str_contains($u, '?page=')));
        $this->assertNotEmpty($crawled, 'its first pages were read before the stop');
        $this->assertLessThan(6, count($crawled), 'the pages it handed on after the stop are never read');
        $this->assertContains('stop', array_column($tool->trace()['decisions'], 'action'));
    }
}
