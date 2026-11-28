<?php
namespace App\Test\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use App\Lib\Harvester\Service\Marks\MarkUndo;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Undo of the latest mark (spec item 22): each row the mark changed goes back to its state, reason, code and note exactly,
 * labelled as it is again; a row that changed since keeps its change; only the latest mark, within ten minutes; a cell mark
 * is taken back as Clear mark does it.
 */
final class MarkUndoTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private string $ds;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_mark_undo_');
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false);
        $this->ds = $this->svc->createCustomDataset(new WorkspaceContext('ws1'), 'Dentists', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone']])->id;
    }

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        TestDir::remove($this->dir, 'sj_mark_undo_');
    }

    private function row(string $name, string $phone = '0522112233'): string
    {
        $id = RunService::newRowId();
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow($id, $this->ds, 1, ['name' => $name, 'phone' => $phone],
            ['host' => 'dir.example', 'url' => 'https://dir.example/' . $id], [], 80, 'pending', null, $id));
        return $id;
    }

    private function find(string $id): DatasetRow
    {
        foreach ($this->svc->rows($this->ds, ['includeCut' => true]) as $r) { if ($r->id === $id) { return $r; } }
        $this->fail('no row ' . $id);
    }

    /** Marks $ids $mark through the undo record, as MarksController does. @return array the record */
    private function mark(array $ids, string $mark, array $reasons = [], array $codes = []): array
    {
        [$rows, $before] = $this->svc->markRowsWithBefore($this->ds, $ids, $mark, $reasons, $codes, 'ann');
        $after = [];
        foreach ($rows as $r) { $after[$r->id] = $r->reviewState; }
        return $this->svc->markUndo()->record($this->ds, $mark, $before, $after);
    }

    public function test_undo_restores_each_rows_state_reason_and_code(): void
    {
        $a = $this->row('Dr A');
        $b = $this->row('Dr B');
        $this->svc->markRows($this->ds, [$a], 'keep', [$a => 'Called them, real'], [$a => 'verified'], 'ann');
        $kept = $this->find($a);
        $this->assertSame(['kept', 'verified'], [$kept->reviewState, $kept->reviewCode]);

        $rec = $this->mark([$a, $b], 'cut', [], [$a => 'duplicate', $b => 'duplicate']);
        $this->assertMatchesRegularExpression('/^mu_[0-9a-f]{12}$/', $rec['id']);
        $this->assertSame(['cut', 2], [$rec['mark'], $rec['count']]);
        $this->assertSame(['cut', 'duplicate'], [$this->find($a)->reviewState, $this->find($a)->reviewCode]);

        $labelsBefore = count((new LabelStore($this->dir . '/labels'))->all('ws1'));
        $out = $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann');

        $this->assertSame(['restored' => 2, 'of' => 2], $out);
        $ra = $this->find($a);
        $this->assertSame(['kept', 'Called them, real', 'verified'], [$ra->reviewState, $ra->reviewReason, $ra->reviewCode]);
        $this->assertSame($kept->notes['mark'] ?? null, $ra->notes['mark'] ?? null, 'its note, exactly');
        $this->assertNotNull($ra->notes['mark'] ?? null);
        $rb = $this->find($b);
        $this->assertSame(['pending', null, null], [$rb->reviewState, $rb->reviewReason, $rb->reviewCode]);
        $this->assertArrayNotHasKey('mark', $rb->notes);
        // Each row restored is labelled as its restored state, as a mark is.
        $labels = array_slice((new LabelStore($this->dir . '/labels'))->all('ws1'), $labelsBefore);
        $byRow = [];
        foreach ($labels as $l) { $byRow[$l['row']] = $l['mark']; }
        $this->assertSame([$a => 'keep', $b => 'clear'], [$a => $byRow[$a] ?? null, $b => $byRow[$b] ?? null]);
        $this->assertSame(['restored' => 2, 'of' => 2], $this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['undone'] ?? null, 'the line says it was undone');
    }

    public function test_undo_after_the_rows_changed_restores_only_unchanged_rows(): void
    {
        $a = $this->row('Dr A');
        $b = $this->row('Dr B');
        $rec = $this->mark([$a, $b], 'cut');
        $this->svc->markRows($this->ds, [$b], 'keep', [], [], 'ann');   // another tab keeps b again, without a record of its own

        $out = $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann');

        $this->assertSame(['restored' => 1, 'of' => 2], $out);
        $this->assertSame('pending', $this->find($a)->reviewState);
        $this->assertSame('kept', $this->find($b)->reviewState, 'b stays as it was changed since');
    }

    public function test_the_reason_given_right_after_a_mark_is_part_of_it(): void
    {
        $a = $this->row('Dr A');
        $rec = $this->mark([$a], 'cut');
        $again = $this->mark([$a], 'cut', [], [$a => 'duplicate']);   // the picker's reason, posted as the same mark again
        $this->assertSame($rec['id'], $again['id'], 'one mark');
        $this->assertSame('duplicate', $this->find($a)->reviewCode);

        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $this->assertSame(['pending', null], [$this->find($a)->reviewState, $this->find($a)->reviewCode], 'back past both');
    }

    public function test_the_reason_folding_into_a_mark_starts_its_window_again(): void
    {
        $a = $this->row('Dr A');
        $t0 = Clock::now();
        $rec = $this->mark([$a], 'cut');
        Clock::runFrom($t0 + 400);
        $this->mark([$a], 'cut', [], [$a => 'duplicate']);
        Clock::runFrom($t0 + 700);   // past the first mark's window, within the reason's
        $this->assertSame($rec['id'], $this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['id'] ?? null);
        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
    }

    public function test_the_mark_counts_only_the_rows_it_changed(): void
    {
        $ids = array_map(fn(int $i): string => $this->row('Dr ' . $i), range(1, 5));
        $this->svc->markRows($this->ds, [$ids[0], $ids[1]], 'cut', [], [], 'ann');   // two cut already
        $rec = $this->mark($ids, 'cut');
        $this->assertSame([3, [$ids[2], $ids[3], $ids[4]]], [$rec['count'], array_column($rec['rows'], 'id')], '"3 rows cut"');
        $this->assertSame(['restored' => 3, 'of' => 3], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $this->assertSame(['cut', 'cut', 'pending', 'pending', 'pending'], array_map(fn(string $id): string => $this->find($id)->reviewState, $ids),
            'the two cut before stay cut');
        // A mark that changes nothing and follows no mark of its own leaves the latest record as it is.
        $this->assertSame([], $this->mark([$ids[0]], 'cut'));
        $this->assertSame($rec['id'], $this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['id']);
    }

    public function test_once_a_run_has_read_the_marks_undo_is_refused(): void
    {
        $a = $this->row('Dr A');
        $rec = $this->mark([$a], 'cut');
        $this->assertFalse($this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['used'], 'before a run: Undo is exact');
        // What a run's start does when it reads the marks (ReviewWorkflow::interpretMarksIfChanged): the digest moves.
        $this->svc->patchDataset($this->ds, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['marks_digest' => 'read-by-run-2'])]);

        $this->assertTrue($this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['used']);
        $this->assertSame(['restored' => 0, 'of' => 0], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $this->assertSame('cut', $this->find($a)->reviewState, 'nothing changes');
        // A mark made after that reading is exact again.
        $b = $this->row('Dr B');
        $next = $this->mark([$b], 'cut');
        $this->assertFalse($this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['used']);
        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $next['id'], 'ann'));
    }

    public function test_only_the_latest_mark_can_be_undone(): void
    {
        $a = $this->row('Dr A');
        $b = $this->row('Dr B');
        $old = $this->mark([$a], 'cut');
        $new = $this->mark([$b], 'keep');

        $this->assertSame(['restored' => 0, 'of' => 0], $this->svc->markUndo()->undo($this->ds, $old['id'], 'ann'));
        $this->assertSame(['cut', 'kept'], [$this->find($a)->reviewState, $this->find($b)->reviewState], 'nothing changes');
        $this->assertSame($new['id'], $this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['id']);
        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $new['id'], 'ann'));
        $this->assertSame(['restored' => 0, 'of' => 0], $this->svc->markUndo()->undo($this->ds, $new['id'], 'ann'), 'once');
        $this->assertSame('pending', $this->find($b)->reviewState);
    }

    public function test_a_cell_mark_is_undone(): void
    {
        $a = $this->row('Dr A', '0522112233');
        [$row, $before] = $this->svc->markCellWithBefore($this->ds, $a, 'phone', 'wrong_value', '', 'ann');
        $this->assertNotNull($row);
        $this->assertArrayNotHasKey('phone', $row->fields, 'the value left the row');
        $rec = $this->svc->markUndo()->recordCell($this->ds, 'wrong_value', $a, 'phone', $before);
        $this->assertSame(['row' => $a, 'column' => 'phone', 'before' => null], $rec['cell']);

        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $back = $this->find($a);
        $this->assertSame('0522112233', $back->fields['phone'] ?? null, 'the value is back, as Clear mark puts it');
        $this->assertSame([], $back->cellMarks);

        // Clear mark taken back: the mark it cleared is on the cell again.
        $this->svc->markCell($this->ds, $a, 'phone', 'wrong_value', 'Old number', 'ann');
        [, $before] = $this->svc->markCellWithBefore($this->ds, $a, 'phone', 'clear', '', 'ann');
        $rec = $this->svc->markUndo()->recordCell($this->ds, 'clear', $a, 'phone', $before);
        $this->assertSame(['restored' => 1, 'of' => 1], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $again = $this->find($a);
        $this->assertSame(['wrong_value', 'Old number'], [$again->cellMarks['phone']['code'] ?? null, $again->cellMarks['phone']['text'] ?? null]);
        $this->assertArrayNotHasKey('phone', $again->fields);
    }

    public function test_past_the_window_there_is_nothing_to_undo(): void
    {
        $a = $this->row('Dr A');
        $rec = $this->mark([$a], 'cut');
        $this->assertSame($rec['id'], $this->svc->markUndo()->latest($this->svc->getDataset($this->ds))['id']);
        Clock::runFrom(Clock::now() + MarkUndo::WINDOW + 1);
        $this->assertNull($this->svc->markUndo()->latest($this->svc->getDataset($this->ds)));
        $this->assertSame(['restored' => 0, 'of' => 0], $this->svc->markUndo()->undo($this->ds, $rec['id'], 'ann'));
        $this->assertSame('cut', $this->find($a)->reviewState);
    }
}
