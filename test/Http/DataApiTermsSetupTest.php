<?php

namespace App\Test\Http;

use App\Lib\Engine\DataApi\{ApiTerms, DataApis, DataUse};
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};

/**
 * The person's ask of a search's data (the parked data_api_terms): Advanced setup's "Use of the data", one control (for my own
 * use, the default; kept and refreshed; kept as it is; sold or redistributed), saved with the search; the plan card then drops
 * a data API whose terms it does not fit and says so in one line under the sources. Off, neither shows.
 */
class DataApiTermsSetupTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        putenv('SJ_YOUTUBE_API_KEY=test-youtube-key');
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
        putenv('SJ_YOUTUBE_API_KEY');
        $this->restoreSwitches();
        parent::tearDown();
    }

    /** The channels search waiting on its plan: YouTube's channel search first, a web search beside it. */
    private function seed(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'YouTube channels about making espresso at home', [
            ['name' => 'Channel', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'Subscribers', 'type' => 'number']]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => ['entity_type' => 'YouTube channel'] + $d->sources]);
        $body = ['queries' => ['best home espresso youtube channels'], 'seeds' => [], 'entity_type' => 'YouTube channel',
            'data_apis' => [['api' => 'youtube', 'filters' => ['text' => 'home espresso'], 'why' => 'its own channel search']]];
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        return $ds->id;
    }

    private function pane(string $id): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->get('/datasets/' . $id . '/details/setup')->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    public function test_the_use_of_the_data_is_one_control_in_advanced_setup_and_the_card_says_when_youtube_is_left_out(): void
    {
        $id = $this->seed();
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->assertStringNotContainsString('id="sgc-use"', $this->pane($id), 'off: no such control');
        $this->assertStringContainsString('data API (free)', $this->get('/datasets/' . $id)->assertOk()->getBody());

        putenv('SJ_PARKED_ON=' . DataApis::SWITCH . ',' . ApiTerms::SWITCH);
        $pane = $this->pane($id);
        $this->assertMatchesRegularExpression('#<h4 id="sgc-use-h">Use of the data</h4>#', $pane);
        $this->assertMatchesRegularExpression('#<dt>Rows</dt><dd>For my own use</dd>#', $pane, 'the default');
        preg_match_all('#<input type="radio" name="data_use" value="(\w+)"( checked)?>#', $pane, $m);
        $this->assertSame(['own', 'prospecting', 'refreshed', 'kept', 'resale'], $m[1]);
        $this->assertSame([' checked', '', '', '', ''], $m[2]);
        $this->assertStringContainsString('value="prospecting"> For sales prospecting</label>', $pane);
        $this->assertLessThan(strpos($pane, 'id="sgc-reading"'), strpos($pane, 'id="sgc-use"'), 'after "After each run"');
        $this->assertGreaterThan(strpos($pane, 'id="sgc-delivery"'), strpos($pane, 'id="sgc-use"'));
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('data API (free)', $page, 'for the person\'s own use: YouTube\'s API stays');
        $this->assertStringNotContainsString('left out for its terms', $page);

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $saved = $this->post('/datasets/' . $id . '/settings', ['group' => 'use', 'data_use' => 'resale'])->assertOk()->getBody();
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->assertSame(DataUse::RESALE, $this->svc->getDataset($id)->output[DataUse::KEY] ?? null);
        $this->assertMatchesRegularExpression('#<dt>Rows</dt><dd>Sold or redistributed</dd>#', $saved);
        $this->assertStringContainsString('Saved.', $saved);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('<p class="hint pc-terms" dir="auto">YouTube&#039;s API left out for its terms: its data may not be sold or redistributed. Its pages are read instead.</p>', $page);
        $this->assertStringNotContainsString('data API (free)', $page, 'no line for it: a run reads it no more');
        $this->assertStringContainsString('best home espresso youtube channels', $page, 'the web search stays');

        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        $this->post('/datasets/' . $id . '/settings', ['group' => 'use', 'data_use' => 'anything'])->assertOk();
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->assertSame(DataUse::OWN, $this->svc->getDataset($id)->output[DataUse::KEY] ?? null, 'an unknown choice is the default');
        $this->assertSame('YouTube channel', $this->svc->getDataset($id)->sources['entity_type'] ?? null, 'the rest of the search as it was');
    }
}
