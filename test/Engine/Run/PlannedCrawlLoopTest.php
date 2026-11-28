<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Run\{ActionLoop, ActionModel, CrawlAction, LoopParts, PlanPriors, StopRules};
use App\Lib\Harvester\Campaign\CrawlTool;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Provider\Crawl\{CrawlAccess, CrawlJobStore, UjeebuCrawlClient};
use App\Lib\Harvester\Read\PageCache;
use App\Test\Provider\Crawl\ScriptedCrawlTransport;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * A crawl the plan asks for (the parked planner_crawl) in engine v2's action loop: started before the loop as the pass starts
 * it, its job and pages are the crawl family's (crawl:<host>) with v2_crawl on, ranked with the other actions at the plan's
 * rank, and the zero-yield rule leaves it and cancels its job; with v2_crawl off its pages are its host's, on the crawl
 * tool's own share, as today.
 */
final class PlannedCrawlLoopTest extends TestCase
{
    private const START = 'https://members.example.test/directory';
    use \App\Test\Support\CommittedSwitches;

    private string $dir;
    private PageCache $cache;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_plannedloop_');
        $this->parked(['v2_crawl', 'planner_crawl']);
        $this->cache = new PageCache($this->dir . '/cache');
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        TestDir::remove($this->dir, 'sj_plannedloop_');
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, (string) json_encode($body, JSON_UNESCAPED_SLASHES), ['Content-Type' => 'application/json']);
    }

    /**
     * A made-up web: a web search that finds one page of 3 firms elsewhere, and the members' directory the plan crawls, its
     * start page and $members pages of one member each ($rows: whether they hold one). The crawl is started as the pass starts
     * it (CrawlTool::startPlanned). @return array{0: LoopRig, 1: ScriptedCrawlTransport, 2: CrawlTool}
     */
    private function rig(int $members = 3, bool $rows = true, bool $finished = true): array
    {
        $member = static fn(int $i): string => self::START . '/member-' . $i;
        $pages = ['https://elsewhere.example.test/list' => [['name' => 'Firm A'], ['name' => 'Firm B'], ['name' => 'Firm C']], self::START => []];
        $crawled = [['seq' => 1, 'url' => self::START, 'state' => 'done', 'depth' => 0, 'credits' => 10, 'http_status' => 200, 'markdown' => '# Members', 'links' => []]];
        foreach (range(1, $members) as $i) {
            $pages[$member($i)] = $rows ? [['name' => "Member $i", 'phone' => '0400000' . $i]] : [];
            $crawled[] = ['seq' => $i + 1, 'url' => $member($i), 'state' => 'done', 'depth' => 1, 'credits' => 10, 'http_status' => 200, 'markdown' => "# Member $i", 'links' => []];
        }
        $rig = LoopRig::make(['member companies' => ['https://elsewhere.example.test/list']], $pages);
        $rig->frontier->add(\App\Lib\Harvester\Frontier\Cursor::forInput(new \App\Lib\Harvester\Discovery\DiscoveryInput('query', 'member companies'), [], \App\Lib\Harvester\Frontier\Cursor::FROM_PLAN));
        $http = (new ScriptedCrawlTransport())
            ->on('POST', '/crawl/quote', self::json(200, ['estimate' => true, 'mode' => 'crawl', 'format' => 'markdown', 'js' => true, 'credits_per_page' => 10,
                'max_pages' => 30, 'max_depth' => 20, 'max_credits' => 300, 'credits_ceiling' => 300]))
            ->on('POST', '/crawl', self::json(202, ['job_id' => 'c_1', 'status' => 'pending']))
            ->on('GET', '/crawl/c_1/pages?after=0', self::json(200, ['job_id' => 'c_1', 'status' => $finished ? 'completed' : 'processing', 'finished' => $finished,
                'pages' => $crawled, 'next_after' => count($crawled), 'has_more' => false]))
            ->on('GET', '/crawl/c_1', self::json(200, ['job_id' => 'c_1', 'status' => 'completed', 'finished' => true, 'credits_used' => 10 * count($crawled)]))
            ->on('DELETE', '/crawl/c_1', self::json(200, ['job_id' => 'c_1', 'status' => 'cancelled', 'finished' => true, 'credits_used' => 10 * count($crawled)]));
        $client = new UjeebuCrawlClient($http, 'https://api.example.test', 'KEY', 'ApiKey', new CrawlAccess());
        $tool = new CrawlTool($client, new CrawlJobStore($this->dir . '/jobs'), $this->cache, $rig->meter, [], [], new HostKnowledge(), 'company', 'search', 'ds1', 'pass1',
            ['members'], ['max_credits' => 2000, 'target_rows' => 0], ['poll_seconds' => 0, 'pause_after_pages' => 100], [], 10, 'ujeebu-prod', 1.0,
            static fn(): int => 1_795_000_000, static function (int $s): void {});
        $tool->usePlanned([['url' => self::START, 'include' => ['/directory/**'], 'role' => 'holds_detail', 'pages' => 30, 'why' => 'one page a member']]);
        $rig->stepper->useCrawl($tool, $rig->tally);
        foreach ($tool->startPlanned($rig->frontier, $rig->scheduler, $rig->events) as $root) { $rig->frontier->add($root); }
        return [$rig, $http, $tool];
    }

    /** The plan's priors: the web search first, the crawl of the members' directory second. */
    private static function priors(): PlanPriors
    {
        return PlanPriors::fromPlanBody(['v2' => ['actions' => [['tool' => 'web_search', 'query' => 'member companies'],
            ['tool' => 'crawl_site', 'url' => self::START, 'site' => 'members.example.test', 'pattern' => '/directory/**', 'role' => 'holds_detail']]]]);
    }

    private static function action(): \Closure
    {
        return static fn(LoopParts $p): ?CrawlAction => CrawlAction::forPass($p->stepper->crawl(), null, true);
    }

    public function test_with_v2_crawl_on_a_planned_crawl_is_its_own_family_at_the_plan_s_rank_ranked_with_the_other_actions(): void
    {
        [$rig, $http, $tool] = $this->rig();
        $loop = new ActionLoop(new ActionModel(self::priors()), new StopRules(), null, [], null, null, self::action());
        $loop->run($rig->parts());

        $this->assertSame(['POST /crawl/quote', 'POST /crawl'], array_slice($http->calls(), 0, 2), 'started at the pass\'s start, before any row');
        $fams = array_column($loop->trace()['families'], null, 'family');
        $this->assertSame(['crawl', 3], [$fams['crawl:members.example.test']['type'], $fams['crawl:members.example.test']['rows']], 'its members\' rows are the crawl family\'s');
        $this->assertSame(3, $fams['page:elsewhere.example.test']['rows'], 'the web search\'s page keeps its own');
        $this->assertSame([self::START . '/member-1', self::START . '/member-2', self::START . '/member-3'],
            array_values(array_filter($rig->read, static fn(string $u): bool => str_starts_with($u, self::START))), 'each member\'s page read once (the start page is the way in)');
        $root = array_values(array_filter($rig->frontier->all(), [CrawlTool::class, 'isPlanned']))[0];
        $this->assertSame(1, self::priors()->rank($root), 'the plan\'s rank');
        $this->assertCount(6, $rig->rows->rows);
    }

    public function test_the_zero_yield_rule_leaves_a_planned_crawl_whose_pages_keep_nothing_and_cancels_its_job(): void
    {
        [$rig, $http, $tool] = $this->rig(members: 8, rows: false, finished: false);
        $loop = new ActionLoop(new ActionModel(self::priors()), new StopRules(), null, [], null, null, self::action());
        $loop->run($rig->parts());

        $fam = array_column($loop->trace()['families'], null, 'family')['crawl:members.example.test'];
        $this->assertSame('zero_streak', $fam['left']);
        $this->assertContains('DELETE /crawl/c_1', $http->calls(), 'its job, still running, is cancelled: no billing runs on');
        $k = (int) \App\Lib\Engine\Thresholds::get('action.zero_streak');
        $this->assertCount($k, array_filter($rig->read, static fn(string $u): bool => str_starts_with($u, self::START)), 'left after its last ' . $k . ' pages kept no row');
    }

    public function test_with_v2_crawl_off_its_pages_are_its_host_s_on_the_crawl_tool_s_own_share(): void
    {
        $this->parked(['planner_crawl'], ['v2_crawl']);   // v2_crawl is on as committed: off here
        [$rig, $http] = $this->rig();
        $loop = new ActionLoop(new ActionModel(self::priors()), new StopRules());
        $loop->run($rig->parts());

        $this->assertContains('POST /crawl', $http->calls());
        $fams = array_column($loop->trace()['families'], null, 'family');
        $this->assertArrayNotHasKey('crawl:members.example.test', $fams);
        $this->assertSame(3, $fams['page:members.example.test']['rows'], 'its pages are its host\'s, as a crawl\'s are with v2_crawl off');
        $this->assertCount(6, $rig->rows->rows);
    }
}
