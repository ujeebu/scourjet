<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider};

/**
 * Undo of a mark against a run's start (spec item 22, the batch review): before a run reads the marks, Undo puts the rows back
 * exactly; once a run has started and read them into the search's rules (ReviewWorkflow::interpretMarksIfChanged), Undo is
 * refused and the line under the toolbar says to restore rows from the Cut view, with no Undo to press.
 */
final class MarkUndoRunTest extends ScourjetHttpTestCase
{
    private RunService $svc;
    private FakeLlm $llm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->llm = (new FakeLlm())->pushExtract(['guidance' => 'no chains', 'exclude_rules' => [['field' => 'name', 'contains' => 'Chain']],
            'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $this->llm, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'));
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        parent::tearDown();
    }

    public function test_cut_then_undo_with_no_run_is_exact(): void
    {
        [$id, $chain] = $this->seed();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut'])->assertOk();
        $this->assertStringContainsString('1 row cut', $this->line($id));
        $this->htmx('/datasets/' . $id . '/rows/undo', ['undo' => $this->undoId($id)])->assertOk();
        $this->assertSame('pending', $this->state($chain));
        $this->assertSame('<span>Undone.</span>', $this->line($id));
    }

    public function test_cut_then_a_run_starts_then_undo_is_refused_with_its_line(): void
    {
        [$id, $chain] = $this->seed();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut'])->assertOk();
        $undo = $this->undoId($id);

        $this->svc->startRun($id);   // the run's start reads the marks into the search's rules
        $this->assertCount(1, $this->llm->calls, 'the marks were read');

        $line = $this->line($id);
        $this->assertSame('<span>A run already used these marks. Restore rows from the Cut view.</span>', $line);
        $this->assertStringNotContainsString('rows/undo', $line, 'no Undo to press');
        $this->htmx('/datasets/' . $id . '/rows/undo', ['undo' => $undo])->assertOk();
        $this->assertSame('cut', $this->state($chain), 'refused: the row stays cut');
        $this->assertSame('<span>A run already used these marks. Restore rows from the Cut view.</span>', $this->line($id));
    }

    public function test_restore_then_undo_puts_the_cut_back_exactly(): void
    {
        [$id, $chain] = $this->seed();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut', 'reasons' => [$chain => 'A chain'], 'codes' => [$chain => 'wrong_entity']])->assertOk();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'restore'])->assertOk();
        $this->assertSame('kept', $this->state($chain), 'restored: kept, so no automatic cut takes it');
        $this->assertStringStartsWith('<span>1 row restored</span><span aria-hidden="true"> · </span><button', $this->line($id));

        $this->htmx('/datasets/' . $id . '/rows/undo', ['undo' => $this->undoId($id)])->assertOk();
        $row = (new RowStores($this->tmpDir . '/rows'))->find($chain);
        $this->assertSame(['cut', 'A chain', 'wrong_entity'], [$row->reviewState, $row->reviewReason, $row->reviewCode], 'the cut as it was');
        $this->assertSame('<span>Undone.</span>', $this->line($id));
    }

    public function test_restore_then_a_run_starts_says_to_mark_the_rows_again(): void
    {
        [$id, $chain] = $this->seed();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'cut'])->assertOk();
        $this->htmx('/datasets/' . $id . '/rows/mark', ['ids' => [$chain], 'mark' => 'restore'])->assertOk();
        $this->svc->startRun($id);
        $this->assertSame('<span>A run already used these marks. Mark the rows again to change them.</span>', $this->line($id), 'no view named that is gone');
    }

    /** A done search with an approved plan and one row. @return array{0: string, 1: string} the search and its row */
    private function seed(): array
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca']], PlanStatus::Draft, [], [], [], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->updateDataset($ds->id, ['search' => SearchState::fresh([])->with(['status' => 'done'])->toArray()]);
        $row = RunService::newRowId();
        (new RowStores($this->tmpDir . '/rows'))->save(new DatasetRow($row, $ds->id, 1, ['name' => 'Dr Chain'],
            ['host' => 'clinic.example', 'url' => 'https://clinic.example/'], [], 80, 'pending', null, $row));
        return [$ds->id, $row];
    }

    private function htmx(string $path, array $body): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function undoId(string $id): string
    {
        return (string) ($this->svc->getDataset($id)->stats['mark_undo']['id'] ?? '');
    }

    private function state(string $row): string
    {
        return (new RowStores($this->tmpDir . '/rows'))->find($row)->reviewState;
    }

    /** The line under the toolbar as the page has it: what is inside #wb-marks. */
    private function line(string $id): string
    {
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertSame(1, preg_match('#<p id="wb-marks"[^>]*>(.*?)</p>#s', $page, $m), 'the line is on the page');
        return $m[1];
    }
}
