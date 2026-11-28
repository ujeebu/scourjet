<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * A crawl the plan asks for (the parked planner_crawl) on the plan card: listed as a source line ("Site crawls", its pages'
 * pattern and its start page), and the person may take it out of the plan, as any other source.
 */
class PlanCardCrawlTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private RunService $svc;

    private const URL = 'https://www.members.example.org/membership/members';

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $starter = new class implements SearchStarter { public function dispatch(string $datasetId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $starter);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    public function test_the_card_lists_the_planned_crawl_and_the_person_may_remove_it(): void
    {
        $this->parked([], [\App\Lib\Engine\Plan\CrawlSite::SWITCH]);   // planner_crawl is on as committed: off first
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Member companies of techUK', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'url']]);
        $body = ['queries' => ['techUK member companies'], 'seeds' => [], 'entity_type' => 'company',
            'crawls' => [['url' => self::URL, 'include' => ['/membership/members/**'], 'role' => 'holds_detail', 'pages' => 30, 'why' => 'one page a member']],
            'v2' => ['model' => 'm', 'one_row' => 'a member company', 'named' => [], 'notes' => [], 'actions' => [
                ['tool' => 'web_search', 'query' => 'techUK member companies'],
                ['tool' => 'crawl_site', 'url' => self::URL, 'site' => 'members.example.org', 'pattern' => '/membership/members/**', 'role' => 'holds_detail', 'why' => 'one page a member']]]];
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);

        $this->assertStringNotContainsString('www.members.example.org/membership/members/**', $this->get('/datasets/' . $ds->id)->assertOk()->getBody(),
            'off: no run of the plan starts it, so the card does not list it');
        $this->parked([\App\Lib\Engine\Plan\CrawlSite::SWITCH]);
        $page = $this->get('/datasets/' . $ds->id)->assertOk()->getBody();
        $this->assertStringContainsString('www.members.example.org/membership/members/**', $page, 'the crawl\'s line: its pages\' pattern');
        $this->assertStringContainsString('Site crawls', $page);

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $card = $this->post('/datasets/' . $ds->id . '/plan-card/sites', ['op' => 'remove', 'kind' => 'crawl', 'value' => self::URL])->assertOk()->getBody();
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->assertStringContainsString('Removed from the plan.', $card);
        $after = $this->svc->approvedPlan($ds->id)->body;
        $this->assertArrayNotHasKey('crawls', $after, 'no crawl starts in its next pass');
        $this->assertSame(['techUK member companies'], $after['queries'], 'the rest of the plan as it was');
        $this->assertStringNotContainsString('www.members.example.org/membership/members/**', $card);
    }
}
