<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Refresh\RefreshSessions;
use App\Lib\Harvester\Repository\File\FileCancellationStore;
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};

/**
 * The workbook's refresh views (the parked refresh_core): the Changes view of the search's sheet (what a refresh found, one
 * status at a time), a changed value's History in the cell bar and its Restore; none of them while the switch is off.
 */
class RefreshViewsTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private string|false $parked = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parked = getenv('SJ_PARKED_ON');
        putenv('SJ_PARKED_ON=' . RefreshSessions::SWITCH);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try {
            return $method === 'GET' ? $this->get($path) : $this->post($path, $body);
        } finally {
            unset($_SERVER['HTTP_HX_REQUEST']);
        }
    }

    private function row(string $dsId, string $name, string $price, string $url): DatasetRow
    {
        $id = RunService::newRowId();
        $r = new DatasetRow($id, $dsId, 1, ['name' => $name, 'price' => $price], ['source' => 'extract', 'host' => parse_url($url, PHP_URL_HOST), 'url' => $url], [], 80,
            'pending', null, $id, ['name' => [['value' => $name, 'url' => $url, 'host' => parse_url($url, PHP_URL_HOST), 'at' => '2026-11-20T09:00:00Z']],
                'price' => [['value' => $price, 'url' => $url, 'host' => parse_url($url, PHP_URL_HOST), 'at' => '2026-11-20T09:00:00Z']]],
            [['url' => $url, 'host' => parse_url($url, PHP_URL_HOST), 'at' => '2026-11-20T09:00:00Z']]);
        (new RowStores($this->tmpDir . '/rows'))->save($r);
        return $r;
    }

    /** A search whose refresh found a price changed and an entry gone: its change set told, as a refresh's end tells it. @return array{string, string} */
    private function refreshed(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'robot vacuum prices', [
            ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price'],
        ]);
        $list = 'https://deals.example/robots';
        $t50 = $this->row($ds->id, 'Ecovacs T50', '399', $list);
        $this->row($ds->id, 'Mova E40', '379', $list);
        $state = SearchState::fresh([])->with(['status' => 'done', 'stopReason' => 'max_passes', 'refresh' => RefreshSessions::stateFor('schedule')]);
        $this->svc->updateDataset($ds->id, ['search' => $state->toArray()]);
        $refresh = $this->svc->refresh();
        $refresh->begin($ds->id, $state->id);
        $refresh->store()->appendTape($ds->id, $state->id, ['t' => 'read', 'url' => $list, 'family' => 'f', 'page' => 1, 'ok' => true, 'entries' => 1, 'run' => 'r1']);
        $refresh->store()->appendTape($ds->id, $state->id, ['t' => 'seen', 'row' => $t50->id, 'outcome' => 'same', 'url' => $list, 'fields' => ['name' => 'Ecovacs T50', 'price' => '349'], 'run' => 'r1']);
        $this->assertNotNull($refresh->finish($ds->id));
        return [$ds->id, $t50->id];
    }

    public function test_the_changes_view_tells_what_the_refresh_found(): void
    {
        [$id] = $this->refreshed();

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('data-tab="changes"', $page, 'the sheet has its Changes view');
        $body = $this->htmx('GET', '/datasets/' . $id . '/details/changes')->assertOk()->getBody();
        $this->assertStringContainsString('data-changes', $body);
        $this->assertStringContainsString('Changed · 1', $body);
        $this->assertStringContainsString('Missing · 1', $body);
        $this->assertStringContainsString('Ecovacs T50', $body);
        $this->assertStringContainsString('<s>399</s> → 349', $body);
        $this->assertMatchesRegularExpression('#data-status="missing"[^>]*hidden>#', $body, 'one status at a time: Changed first');
        $this->assertStringContainsString('no longer lists it', $body);
        $this->assertStringContainsString('scheduled', $body);
    }

    public function test_a_changed_value_shows_its_history_and_an_earlier_version_is_restored(): void
    {
        [$id, $rowId] = $this->refreshed();

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('id="wb-hist"', $page);
        $this->assertMatchesRegularExpression('#id="r-' . $rowId . '"[^>]*data-cell-hist="\[0,2\]"#', $page, 'the price has two versions, the name none');
        $hist = $this->htmx('GET', '/datasets/' . $id . '/cells/history?row=' . $rowId . '&column=price')->assertOk()->getBody();
        $this->assertStringContainsString('Versions of this value', $hist);
        $this->assertStringContainsString('Changed by a refresh', $hist);
        $this->assertStringContainsString('First read', $hist);
        $this->assertStringContainsString('data-restore="0"', $hist);
        $this->assertStringNotContainsString('data-restore="1"', $hist, 'the value now is not restorable');

        $back = $this->htmx('POST', '/datasets/' . $id . '/cells/restore', ['row' => $rowId, 'column' => 'price', 'version' => '0'])->assertOk()->getBody();
        $this->assertStringContainsString('id="r-' . $rowId . '"', $back, 'the row comes back in place');
        $this->assertSame('399', (new RowStores($this->tmpDir . '/rows'))->find($rowId)->fields['price']);
        $this->htmx('POST', '/datasets/' . $id . '/cells/restore', ['row' => $rowId, 'column' => 'price', 'version' => '9'])->assertStatus(422);
    }

    public function test_none_of_it_while_the_switch_is_off(): void
    {
        [$id, $rowId] = $this->refreshed();
        putenv('SJ_PARKED_ON');

        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringNotContainsString('data-tab="changes"', $page);
        $this->assertStringNotContainsString('id="wb-hist"', $page);
        $this->htmx('GET', '/datasets/' . $id . '/details/changes')->assertNotFound();
        $this->htmx('GET', '/datasets/' . $id . '/cells/history?row=' . $rowId . '&column=price')->assertNotFound();
    }
}
