<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Entity\{MatchResult, MergePolicy};
use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/**
 * Structured marks (F1): a row mark carries a reason code, a cell can be marked wrong, and
 * every mark is a labelled example in the workspace's label store.
 */
final class MarkLabelsTest extends TestCase
{
    private string $dir;
    private RunService $svc;
    private LabelStore $labels;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_marks_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false);
        $this->labels = new LabelStore($this->dir . '/labels');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function seed(string $workspace = 'ws1'): string
    {
        return $this->svc->createCustomDataset(new WorkspaceContext($workspace), 'Shops in town', [
            ['name' => 'shop_name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'phone', 'type' => 'phone'],
            ['name' => 'website', 'type' => 'url'],
            ['name' => 'notes', 'type' => 'string'],
        ])->id;
    }

    private function addRow(string $dsId, array $fields): string
    {
        $id = RunService::newRowId();
        $url = 'https://dir.example/shops/city/shop-' . substr($id, -4);
        $sources = [];
        foreach ($fields as $k => $v) { $sources[$k] = [['value' => $v, 'host' => 'dir.example', 'url' => $url, 'at' => '2026-11-01T00:00:00Z']]; }
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow(
            $id, $dsId, 1, $fields, ['host' => 'dir.example', 'url' => $url], [], 80, 'pending', null, $id, $sources,
        ));
        return $id;
    }

    public function test_a_cut_with_a_reason_code_is_saved_on_the_row_and_labelled(): void
    {
        $ds = $this->seed();
        $r = $this->addRow($ds, ['shop_name' => 'Shops of the city', 'phone' => '0522 11 22 33']);

        $this->svc->markRows($ds, [$r], 'cut', [$r => 'a list page'], [$r => 'not_entity'], 'alice');

        $row = $this->svc->rows($ds, ['includeCut' => true])[0];
        $this->assertSame('not_entity', $row->reviewCode);
        $this->assertSame('a list page', $row->reviewReason);
        $l = $this->labels->current('ws1');
        $this->assertCount(1, $l);
        $this->assertEquals(['dataset' => $ds, 'row' => $r, 'column' => null, 'mark' => 'cut', 'code' => 'not_entity', 'text' => 'a list page',
            'value' => 'Shops of the city', 'host' => 'dir.example', 'layout' => '/shops/city/{slug}', 'entity_type' => 'shop', 'user' => 'alice'],
            array_intersect_key($l[0], array_flip(['dataset', 'row', 'column', 'mark', 'code', 'text', 'value', 'host', 'layout', 'entity_type', 'user'])));
        $this->assertSame(['shop_name' => 'text:shop_name', 'phone' => 'phone', 'website' => 'url', 'notes' => 'text:notes'], $l[0]['field_types']);
        $this->assertSame(['shop_name' => 'Shops of the city', 'phone' => '0522 11 22 33'], $l[0]['fields']);
        $this->assertSame(1, $l[0]['v']);
        $this->assertSame([], $this->labels->current('other'), 'labels stay in their workspace');
    }

    public function test_a_code_that_is_not_the_marks_own_is_dropped_and_free_text_maps_by_keyword(): void
    {
        $ds = $this->seed();
        $a = $this->addRow($ds, ['shop_name' => 'A']);
        $b = $this->addRow($ds, ['shop_name' => 'B']);
        $this->svc->markRows($ds, [$a], 'keep', [], [$a => 'duplicate']);
        $this->svc->markRows($ds, [$b], 'cut', [$b => 'duplicate of A']);

        $rows = [];
        foreach ($this->svc->rows($ds, ['includeCut' => true]) as $x) { $rows[$x->id] = $x; }
        $this->assertNull($rows[$a]->reviewCode);
        $this->assertSame('duplicate', $rows[$b]->reviewCode);
        // Clearing drops the code, and the label.
        $this->svc->markRows($ds, [$b], 'clear');
        $this->assertNull($this->svc->rows($ds)[1]->reviewCode);
        $this->assertSame([$a], array_column($this->labels->current('ws1'), 'row'));
    }

    public function test_a_cut_with_no_reason_is_labelled_other(): void
    {
        $ds = $this->seed();
        $a = $this->addRow($ds, ['shop_name' => 'A']);
        $this->svc->markRows($ds, [$a], 'cut');
        $this->assertSame('other', $this->labels->current('ws1')[0]['code']);
    }

    public function test_a_restore_is_labelled_a_keep_with_no_reason(): void
    {
        // Restore on a cut row: the person says the cut was wrong. No reason is asked, and none sent is kept.
        $ds = $this->seed();
        $a = $this->addRow($ds, ['shop_name' => 'A']);
        $this->svc->markRows($ds, [$a], 'cut', [$a => 'a list page'], [$a => 'not_entity'], 'alice');
        $this->svc->markRows($ds, [$a], 'restore', [$a => 'typed anyway'], [$a => 'verified'], 'alice');

        $l = $this->labels->current('ws1');
        $this->assertCount(1, $l);
        $this->assertEquals(['row' => $a, 'mark' => 'keep', 'code' => null, 'text' => '', 'user' => 'alice'],
            array_intersect_key($l[0], array_flip(['row', 'mark', 'code', 'text', 'user'])));
        $this->assertSame(['cut', 'keep'], array_column($this->labels->all('ws1'), 'mark'));
    }

    public function test_marking_the_same_state_again_without_a_code_keeps_it(): void
    {
        $ds = $this->seed();
        $a = $this->addRow($ds, ['shop_name' => 'A']);
        $this->svc->markRows($ds, [$a], 'keep', [], [$a => 'verified']);
        $this->svc->markRows($ds, [$a], 'keep', [$a => 'called them']);
        $this->assertSame('verified', $this->svc->rows($ds)[0]->reviewCode);
    }

    public function test_a_wrong_value_cell_mark_removes_the_value_reversibly_and_is_labelled(): void
    {
        $ds = $this->seed();
        $r = $this->addRow($ds, ['shop_name' => 'A', 'phone' => '0522 11 22 33']);

        $row = $this->svc->markCell($ds, $r, 'phone', 'wrong_value', '', 'bob');
        $this->assertArrayNotHasKey('phone', $row->fields);
        $this->assertSame('0522 11 22 33', $row->cellMarks['phone']['removed']);
        $this->assertArrayNotHasKey('phone', $row->fieldSources, 'it forms no merge key');
        $this->assertNotEmpty($row->cellMarks['phone']['sources'], 'the value stays in the row history');
        $l = $this->labels->current('ws1')[0];
        $this->assertSame(['phone', 'cell', 'wrong_value', '0522 11 22 33', 'phone'], [$l['column'], $l['mark'], $l['code'], $l['value'], $l['field_type']]);
        $this->assertStringStartsWith('https://dir.example/shops/city/', $l['url']);

        $back = $this->svc->markCell($ds, $r, 'phone', 'clear');
        $this->assertSame('0522 11 22 33', $back->fields['phone']);
        $this->assertSame([], $this->labels->current('ws1'));
    }

    public function test_a_cell_mark_recomputes_the_rows_dedup_key(): void
    {
        $ds = $this->seed();
        $this->svc->patchDataset($ds, static fn($d): array => ['dedupKey' => ['phone', 'shop_name']]);
        $r = $this->addRow($ds, ['shop_name' => 'A', 'phone' => '0522 11 22 33']);
        $row = $this->svc->markCell($ds, $r, 'phone', 'other_entity');
        $this->assertSame('shop_name:a', $row->dedupKey);
        $this->assertSame('phone:0522 11 22 33', $this->svc->markCell($ds, $r, 'phone', 'clear')->dedupKey);
    }

    public function test_a_wrong_column_value_moves_to_an_empty_compatible_column_and_is_labelled(): void
    {
        $ds = $this->seed();
        $r = $this->addRow($ds, ['shop_name' => 'A', 'phone' => 'open on sundays']);
        $this->assertNull($this->svc->markCell($ds, $r, 'phone', 'wrong_column', '', '', 'website'), 'a url column takes no phone value');
        $this->assertNull($this->svc->markCell($ds, $r, 'phone', 'wrong_value', '', '', 'notes'), 'only a wrong column moves');
        $row = $this->svc->markCell($ds, $r, 'phone', 'wrong_column', '', '', 'notes');
        $this->assertSame('open on sundays', $row->fields['notes']);
        $this->assertArrayNotHasKey('phone', $row->fields);
        $l = $this->labels->current('ws1')[0];
        $this->assertSame(['wrong_column', 'notes'], [$l['code'], $l['moved_to']]);
        $this->assertNull($this->svc->markCell($ds, $this->addRow($ds, ['shop_name' => 'B', 'phone' => '1', 'notes' => 'x']), 'phone', 'wrong_column', '', '', 'notes'),
            'never over a value');
    }

    public function test_a_cell_mark_needs_a_schema_column_and_a_cell_reason(): void
    {
        $ds = $this->seed();
        $r = $this->addRow($ds, ['shop_name' => 'A', 'phone' => '1']);
        $this->assertNull($this->svc->markCell($ds, $r, 'nope', 'wrong_value'));
        $this->assertNull($this->svc->markCell($ds, $r, 'phone', 'duplicate'));
        $this->assertNull($this->svc->markCell($ds, $r, 'website', 'wrong_value'), 'an empty cell has nothing to mark');
        $this->assertSame([], $this->labels->all('ws1'));
    }

    public function test_a_later_merge_never_brings_a_removed_value_back(): void
    {
        $ds = $this->seed();
        $r = $this->addRow($ds, ['shop_name' => 'A', 'phone' => '0522 11 22 33']);
        $this->svc->markCell($ds, $r, 'phone', 'wrong_value');

        $rows = new \App\Lib\Harvester\Service\Rows(new FileRowRepository($this->dir . '/rows'),
            new \App\Lib\Harvester\Repository\File\FileRunRepository($this->dir . '/runs'), $this->recordsOf(), $this->frontOf());
        $changed = null; $filled = null;
        $after = $rows->mergeIntoRow(new MergePolicy($this->svc->getDataset($ds)->schema, \App\Lib\Harvester\Entity\Normalizer::forLocation(null)), $ds, $r,
            ['shop_name' => 'A', 'phone' => '0522 11 22 33', 'website' => 'https://a.example'],
            ['host' => 'other.example', 'url' => 'https://other.example/a', 'at' => '2026-11-02T00:00:00Z'], MatchResult::new(), $changed, $filled);
        $this->assertArrayNotHasKey('phone', $after->fields);
        $this->assertSame('https://a.example', $after->fields['website']);
        $this->assertSame('wrong_value', $after->cellMarks['phone']['code']);
    }

    public function test_two_rows_marking_the_sites_phone_as_another_entrys_teach_the_host(): void
    {
        $ds = $this->seed();
        $a = $this->addRow($ds, ['shop_name' => 'A', 'phone' => '0522 99 88 77']);
        $b = $this->addRow($ds, ['shop_name' => 'B', 'phone' => '+212 522 99 88 77']);
        $this->svc->markCell($ds, $a, 'phone', 'other_entity');
        $this->assertSame([], $this->svc->hostKnowledge()->siteContacts('dir.example'));
        $this->svc->markCell($ds, $b, 'phone', 'other_entity');
        $this->assertSame(['phone:22998877'], $this->svc->hostKnowledge()->siteContacts('dir.example'));
    }

    private function recordsOf(): \App\Lib\Harvester\Service\DatasetRecords
    {
        $p = (new \ReflectionClass($this->svc))->getProperty('records');
        return $p->getValue($this->svc);
    }

    private function frontOf(): \App\Lib\Harvester\Service\FrontierService
    {
        return new \App\Lib\Harvester\Service\FrontierService(new \App\Lib\Harvester\Repository\File\FileFrontierRepository(null), $this->recordsOf());
    }
}
