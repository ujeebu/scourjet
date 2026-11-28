<?php

namespace App\Test\Service;

use App\Lib\Harvester\Domain\{DatasetRow, PlanStatus, PlanVersion, Run, RunStatus, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FilePlanVersionRepository, FileRowRepository, FileRunRepository};
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * The Details sheet's service reads: Sources (sourcesFor), the duplicate-key preview
 * (dedupCollisions), the per-pass row filter (rows cycle) and plan edits made while a pass runs.
 */
class RunServiceSourcesTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private string $id;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_sources_' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->svc = RunServiceFactory::fileBacked($this->dir);
        $this->id = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string'], ['name' => 'phone', 'type' => 'phone'],
        ])->id;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_new_datasets_list_production_first(): void
    {
        $ds = $this->svc->getDataset($this->id);
        $this->assertSame('ujeebu-prod', $ds->providers['serp'][0]);
        $this->assertSame('ujeebu-prod', $ds->providers['scrape'][0]);
    }

    private function row(int $cycle, string $host, array $fields, string $state = 'pending'): void
    {
        $id = RunService::newRowId();
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow(
            $id, $this->id, $cycle, $fields, ['host' => $host, 'url' => 'https://' . $host . '/'], [], 80, $state, null, $id,
        ));
    }

    private function addRun(int $cycle, RunStatus $status, array $summary = []): Run
    {
        $r = new Run(bin2hex(random_bytes(8)), $this->id, 'plan', $cycle, $status,
            sprintf('2026-11-1%dT10:00:00Z', $cycle), null, $summary, null);
        (new FileRunRepository($this->dir . '/runs'))->save($r);
        return $r;
    }

    private function byHost(array $sources): array
    {
        $out = [];
        foreach ($sources as $s) { $out[$s['host']] = $s; }
        return $out;
    }

    public function test_sources_lists_hosts_with_rows_and_states(): void
    {
        $this->row(1, 'dabadoc.com', ['name' => 'A']);
        $this->row(2, 'dabadoc.com', ['name' => 'B']);
        $this->row(1, 'old.example', ['name' => 'C']);
        $this->svc->updateDataset($this->id, ['sources' => array_replace($this->svc->getDataset($this->id)->sources, ['exclude_hosts' => ['doctolib.fr']])]);
        $this->addRun(1, RunStatus::Complete);
        $this->addRun(2, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => [
            'blocked' => ['pagesjaunes.ma', 'pagesjaunes.ma'], 'thin' => ['thin.example'],
        ]]]);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame(['rows' => 2, 'state' => 'working'], ['rows' => $s['dabadoc.com']['rows'], 'state' => $s['dabadoc.com']['state']]);
        $this->assertSame('working', $s['old.example']['state']);
        $this->assertSame('No new rows in the latest run.', $s['old.example']['reason']);
        $this->assertSame('empty', $s['pagesjaunes.ma']['state'], 'read with no error of its own: it gave nothing, it did not refuse us');
        $this->assertSame(0, $s['pagesjaunes.ma']['rows']);
        $this->assertNotNull($s['pagesjaunes.ma']['reason']);
        $this->assertNotNull($s['pagesjaunes.ma']['next']);
        $this->assertSame('thin', $s['thin.example']['state']);
        $this->assertSame('dropped', $s['doctolib.fr']['state']);
        $this->assertSame('dabadoc.com', $this->svc->sourcesFor($this->id)[0]['host'], 'most rows first');
        $this->assertCount(5, $s, 'one entry per host');
    }

    public function test_blocked_source_shows_its_last_provider_error(): void
    {
        $this->addRun(1, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => [
            'blocked' => ['wall.example'], 'thin' => [],
            'last_errors' => ['wall.example' => ['stage' => 'discover', 'error' => 'HTTP 503 Service Unavailable'], 'serp' => ['stage' => 'search', 'error' => 'HTTP 400']],
        ]]]);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame('blocked', $s['wall.example']['state']);
        $this->assertStringContainsString('HTTP 503 Service Unavailable', (string) $s['wall.example']['reason']);
        $this->assertArrayNotHasKey('serp', $s, 'the SERP pseudo-host is not a source');
    }

    /** A board that does not exist (the site answered 404 for the address the search built) found nothing: never "blocked". */
    public function test_a_host_that_answered_not_found_shows_the_search_found_nothing_there(): void
    {
        $this->addRun(1, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => [
            'blocked' => [], 'thin' => [], 'last_errors' => [], 'skipped' => [], 'not_found' => ['jobs.lever.co'],
        ]]]);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame('not found', $s['jobs.lever.co']['state']);
        $this->assertSame('Nothing at the address searched: the site answered that it does not exist, so the search found nothing there.', $s['jobs.lever.co']['reason']);
        $this->assertNull($s['jobs.lever.co']['next'], 'nothing is dropped from the next pass for it');
    }

    public function test_hosts_blocked_for_scraping_show_as_skipped(): void
    {
        $this->addRun(1, RunStatus::Complete, ['retrospective' => ['source_diagnostics' => [
            'blocked' => [], 'thin' => [], 'skipped' => ['wall.example', 'wall.example'],
        ]]]);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame('skipped', $s['wall.example']['state']);
        $this->assertSame('The site guides say it blocks automated visits, so it was never read.', $s['wall.example']['reason']);
        $this->assertSame(0, $s['wall.example']['rows']);
    }

    public function test_sources_marks_hosts_of_a_running_pass_as_filling_in(): void
    {
        $this->row(1, 'maps.example', ['name' => 'A']);
        $this->addRun(1, RunStatus::Running);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame('filling in', $s['maps.example']['state']);
    }

    public function test_sources_explains_a_plateau_halt_with_dry_seeds(): void
    {
        $this->addRun(1, RunStatus::Halted, ['stopReason' => 'unproductive_sources', 'retrospective' => [
            'source_diagnostics' => ['blocked' => [], 'thin' => []],
            'seed_productivity' => ['planned' => 4, 'dry' => 2, 'tolerance_pct' => 30, 'dry_seeds' => ['https://dead.example/list', 'dentist casablanca']],
        ]]);

        $s = $this->byHost($this->svc->sourcesFor($this->id));

        $this->assertSame('thin', $s['dead.example']['state']);
        $this->assertStringContainsString('30%', (string) $s['dead.example']['next']);
        $this->assertSame('thin', $s['dentist casablanca']['state']);
    }

    public function test_sources_is_empty_without_rows_or_runs(): void
    {
        $this->assertSame([], $this->svc->sourcesFor($this->id));
    }

    public function test_dedup_collisions_counts_rows_sharing_a_key(): void
    {
        $this->row(1, 'a.example', ['name' => 'Dr A', 'phone' => '+212 1']);
        $this->row(1, 'b.example', ['name' => 'dr a ', 'phone' => '+212 2']);
        $this->row(2, 'c.example', ['name' => 'Dr B', 'phone' => '+212 1'], 'cut');

        $this->assertSame(1, $this->svc->dedupCollisions($this->id, ['name']));
        $this->assertSame(1, $this->svc->dedupCollisions($this->id, ['phone']), 'cut rows still count');
        $this->assertSame(0, $this->svc->dedupCollisions($this->id, ['name+phone']));
        $this->assertSame(0, $this->svc->dedupCollisions($this->id, []));
    }

    public function test_rows_filters_by_cycle(): void
    {
        $this->row(1, 'a.example', ['name' => 'one']);
        $this->row(2, 'a.example', ['name' => 'two']);

        $rows = $this->svc->rows($this->id, ['cycle' => '2']);

        $this->assertCount(1, $rows);
        $this->assertSame('two', $rows[0]->fields['name']);
    }

    public function test_editing_the_approved_plan_while_a_pass_runs_makes_a_new_version(): void
    {
        $pv = new PlanVersion('plan-v1', $this->id, 1, 1, ['queries' => ['old']], PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 10], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan('plan-v1');
        $this->addRun(1, RunStatus::Running);

        $next = $this->svc->editPlan('plan-v1', ['queries' => ['new']]);

        $this->assertNotSame('plan-v1', $next->id);
        $this->assertSame(2, $next->version);
        $this->assertSame(PlanStatus::Approved, $next->status);
        $this->assertSame(['verdict' => 'pass'], $next->feasibility);
        $this->assertSame($next->id, $this->svc->approvedPlan($this->id)->id);
        $old = (new FilePlanVersionRepository($this->dir . '/plans'))->find('plan-v1');
        $this->assertSame(PlanStatus::Superseded, $old->status);
        $this->assertSame(['old'], $old->body['queries'], 'the running pass keeps its plan');
    }

    public function test_editing_the_approved_plan_between_passes_edits_in_place(): void
    {
        $pv = new PlanVersion('plan-v1', $this->id, 1, 1, ['queries' => ['old']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->dir . '/plans'))->save($pv);
        $this->svc->approvePlan('plan-v1');
        $this->addRun(1, RunStatus::Complete);

        $edited = $this->svc->editPlan('plan-v1', ['queries' => ['new']]);

        $this->assertSame('plan-v1', $edited->id);
        $this->assertSame(['new'], $this->svc->approvedPlan($this->id)->body['queries']);
    }
}
